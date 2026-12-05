<?php

declare(strict_types=1);

namespace TypechoPlugin\UCenterIntegration;

use Typecho\Db;
use Typecho\Event\Dispatcher;
use Typecho\Event\Event;
use Typecho\Plugin as Hooks;
use Typecho\Plugin\EventProviderInterface;
use Typecho\Plugin\Exception;
use Typecho\Plugin\PluginInterface;
use Typecho\Widget\Helper\Form;
use Utils\Helper;
use Widget\Options;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * 使用 UCenter 登录、注册并同步浏览器会话。
 *
 * @package UCenter 整合
 * @author AI Hobbyist
 * @version 1.0.3
 * @since 2.0.0
 * @link https://github.com/AI-Hobbyist/typecho-uc-integrate
 */
final class Plugin implements PluginInterface, EventProviderInterface
{
    public const ACTIONS = ['ucenter-login', 'ucenter-register', 'ucenter-bind', 'register', 'logout', 'users-profile'];
    public const ROUTES = [
        'ucenter_sync' => ['/api/typecho-sync', 'receive'],
        'ucenter_sync_next' => [SyncFlow::PATH, 'continueSync'],
        'ucenter_avatar' => ['/ucenter-avatar/[hash:string]', 'avatar'],
    ];

    public static function activate(): void
    {
        foreach (['curl', 'dom', 'mbstring', 'openssl'] as $extension) {
            if (!extension_loaded($extension)) {
                throw new Exception('UCenter 插件缺少 PHP 扩展：' . $extension);
            }
        }
        $options = Helper::options();
        foreach (self::ACTIONS as $action) {
            if (isset($options->actionTable[$action]) && $options->actionTable[$action] !== Action::class) {
                throw new Exception('已有插件注册了动作 ' . $action . '，请先解除冲突。');
            }
        }
        foreach (self::ROUTES as $route => [$path, $method]) {
            if (isset($options->routingTable[$route]) && ($options->routingTable[$route]['widget'] ?? null) !== Action::class) {
                throw new Exception('已有插件注册了路由 ' . $route . '，请先解除冲突。');
            }
        }

        (new Accounts(Db::get()))->install();

        // Typecho 的配置 Widget 会缓存 actionTable 与 routingTable。一次写入每张表，避免循环覆盖。
        $actions = $options->actionTable ?: [];
        foreach (self::ACTIONS as $action) {
            $actions[$action] = Action::class;
        }
        Helper::setOption('actionTable', $actions);
        $routes = $options->routingTable;
        unset($routes[0]);
        $pluginRoutes = [];
        foreach (self::ROUTES as $route => [$path, $method]) {
            $pluginRoutes[$route] = ['url' => $path, 'widget' => Action::class, 'action' => $method];
        }
        Helper::setOption('routingTable', $pluginRoutes + $routes);
    }

    public static function deactivate(): void
    {
        $options = Helper::options();
        $actions = $options->actionTable ?: [];
        foreach (self::ACTIONS as $action) {
            if (($actions[$action] ?? null) === Action::class) {
                unset($actions[$action]);
            }
        }
        Helper::setOption('actionTable', $actions);
        $routes = $options->routingTable;
        unset($routes[0]);
        foreach (array_keys(self::ROUTES) as $route) {
            if (($routes[$route]['widget'] ?? null) === Action::class) {
                unset($routes[$route]);
            }
        }
        Helper::setOption('routingTable', $routes);
    }

    public static function register(Dispatcher $events): void
    {
        $events->listen(Hooks::eventName(Options::class, 'callLoginAction'), [self::class, 'loginAction']);
        $events->listen(Hooks::eventName(Options::class, 'callRegisterUrl'), [self::class, 'registerUrl']);
        $events->listen('admin/common.php:begin', [self::class, 'adminBegin']);
        $events->listen('admin/footer.php:begin', [self::class, 'loginLinks']);
        $events->listen('admin/profile.php:bottom', [self::class, 'profileLinks']);
        $events->listen('index.php:begin', [self::class, 'avatarPrefix']);
    }

    public static function config(Form $form): void
    {
        Views::config($form, Settings::defaults());
    }

    public static function configHandle(array $settings, bool $initial): void
    {
        if ($initial) {
            Settings::save($settings, true);
            return;
        }
        $routes = Helper::options()->routingTable;
        $current = $routes['ucenter_sync_next'] ?? null;
        if ($current !== null && ($current['widget'] ?? null) !== Action::class) {
            throw new Exception('已有插件注册了路由 ucenter_sync_next，请先解除冲突。');
        }
        Settings::save($settings, false);
        if ($current === null) {
            unset($routes[0]);
            $route = ['url' => SyncFlow::PATH, 'widget' => Action::class, 'action' => 'continueSync'];
            Helper::setOption('routingTable', ['ucenter_sync_next' => $route] + $routes);
        }
    }

    public static function personalConfig(Form $form): void
    {
    }

    public static function loginAction(Event $event): void
    {
        $settings = Settings::load();
        $options = Helper::options();
        $url = $settings->client() === null || ($_GET['ucenter_local'] ?? null) === '1'
            ? $options->loginAction
            : Helper::security()->getIndex('/action/ucenter-login');
        echo Views::escape($url);
    }

    public static function registerUrl(Event $event): void
    {
        $settings = Settings::load();
        echo Views::escape($settings->values['register_external'] === '1'
            ? $settings->values['register_url']
            : Helper::options()->registerUrl);
    }

    public static function adminBegin(Event $event): void
    {
        self::avatarPrefix($event);
        if (self::script() !== 'register.php') {
            return;
        }
        $settings = Settings::load();
        $options = Helper::options();
        if ($settings->values['register_external'] === '1') {
            $options->response->redirect($settings->values['register_url']);
        }
        if ($settings->client() !== null && $options->allowRegister && !\Widget\User::alloc()->hasLogin()) {
            Views::registration(Helper::security()->getIndex('/action/ucenter-register'), $options->loginUrl);
            exit;
        }
    }

    public static function loginLinks(Event $event): void
    {
        if (self::script() !== 'login.php') {
            return;
        }
        $options = Helper::options();
        $settings = Settings::load();
        if ($settings->client() !== null) {
            $registration = !$options->allowRegister && $settings->values['register_external'] === '1'
                ? $settings->values['register_url'] : null;
            Views::loginLinks($options->loginUrl . '?ucenter_local=1', $registration);
        }
    }

    public static function profileLinks(Event $event): void
    {
        $settings = Settings::load();
        $client = $settings->client();
        if ($client !== null) {
            $uid = (new Accounts(Db::get()))->remoteUid($client->instance(), (int) \Widget\User::alloc()->uid);
            Views::profile($uid, $settings->values['account_url'], Helper::security()->getIndex('/action/ucenter-bind'));
        }
    }

    public static function avatarPrefix(Event $event): void
    {
        if (!defined('__TYPECHO_GRAVATAR_PREFIX__')) {
            define('__TYPECHO_GRAVATAR_PREFIX__', rtrim(Helper::options()->index, '/') . '/ucenter-avatar/');
        }
    }

    private static function script(): string
    {
        return basename($_SERVER['SCRIPT_NAME'] ?? '');
    }
}
