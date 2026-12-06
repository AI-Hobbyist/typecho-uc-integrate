<?php

declare(strict_types=1);

namespace TypechoPlugin\UCenterIntegration;

use RuntimeException;
use Typecho\Common;
use Typecho\Db;

require_once __DIR__.'/SyncProgress.php';
use Typecho\Db\Exception as DbException;
use Typecho\Widget\Exception;
use Utils\PasswordHash;
use Widget\ActionInterface;
use Widget\Base;
use Widget\Logout as NativeLogout;
use Widget\Notice;
use Widget\Register as NativeRegister;
use Widget\Users\Profile as NativeProfile;

final class Action extends Base implements ActionInterface
{
    public function action(): void
    {
        // Widget\Action creates a new request wrapper without the original route parameters.
        $action = basename(rtrim($this->request->getPathInfo() ?? '', '/'));
        switch ($action) {
            case 'ucenter-login':
                $this->login();
                return;
            case 'ucenter-register':
            case 'register':
                $this->registerUser();
                return;
            case 'ucenter-bind':
                $this->bindUser();
                return;
            case 'logout':
                $this->logout();
                return;
            case 'users-profile':
                $this->updateProfile();
                return;
            default:
                throw new Exception('请求的地址不存在。', 404);
        }
    }

    private function login(): void
    {
        $this->requirePost();
        if ($this->user->hasLogin()) {
            $this->response->redirect($this->options->index);
        }
        $settings = Settings::load();
        $client = $settings->client();
        $account = trim($this->text('name'));
        $password = $this->text('password');
        if ($client === null || $account === '' || $password === '') {
            $this->fail('请检查 UCenter 配置并填写账号和密码。', $this->options->loginUrl);
        }
        try {
            $profile = $client->login($account, $password);
            if ($profile === null) {
                sleep(1);
                $this->fail('用户名或密码无效。', $this->options->loginUrl);
            }
            $uid = $this->accounts()->resolve($client->instance(), $profile, $settings->values['default_group']);
            $expire = $this->request->is('remember=1') ? 30 * 86400 : 0;
            if (!$this->user->simpleLogin($uid, false, $expire)) {
                throw new RuntimeException('无法建立本站会话。');
            }
        } catch (RuntimeException $error) {
            $this->fail($error->getMessage(), $this->options->loginUrl);
        } catch (DbException) {
            $this->fail('本站无法保存账号关联。', $this->options->loginUrl);
        }
        $default = $this->user->pass('contributor', true) ? $this->options->adminUrl : $this->options->profileUrl;
        $this->synchronize(
            $settings, $client, $profile['uid'], $this->siteDestination($this->text('referer'), $default), $profile['username'],
        );
    }

    private function registerUser(): void
    {
        $settings = Settings::load();
        if ($settings->values['register_external'] === '1') {
            $this->redirect303($settings->values['register_url']);
        }
        $client = $settings->client();
        if ($client === null) {
            NativeRegister::alloc()->action();
            return;
        }
        $this->requirePost();
        if (!$this->options->allowRegister || $this->user->hasLogin()) {
            throw new Exception('本站当前不允许注册。', 403);
        }
        $account = trim($this->text('name'));
        $mail = trim($this->text('mail'));
        $password = $this->text('password');
        if ($account === '' || mb_strlen($account) > 32 || strlen($mail) > 64 || !filter_var($mail, FILTER_VALIDATE_EMAIL)
            || strlen($password) < 6 || $password !== $this->text('confirm')) {
            $this->fail('请检查用户名、邮箱和两次输入的密码。', $this->options->registerUrl);
        }
        try {
            $remoteUid = $client->register($account, $mail, $password);
            if ($remoteUid === null) {
                $this->fail('UCenter 拒绝注册，请检查账号和邮箱是否已被使用。', $this->options->registerUrl);
            }
            $profile = $client->profile($remoteUid);
            if ($profile === null) {
                throw new RuntimeException('UCenter 账号已创建，请用新账号登录本站。');
            }
            $localUid = $this->accounts()->resolve($client->instance(), $profile, $settings->values['default_group']);
            if (!$this->user->simpleLogin($localUid, false)) {
                throw new RuntimeException('UCenter 账号已创建，请用新账号登录本站。');
            }
        } catch (RuntimeException $error) {
            $this->fail($error->getMessage(), $this->options->loginUrl);
        } catch (DbException) {
            $this->fail('本站暂时无法保存新账号，请用新账号登录重试。', $this->options->loginUrl);
        }
        $this->synchronize($settings, $client, $remoteUid, $this->options->profileUrl);
    }

    private function bindUser(): void
    {
        $this->requirePost();
        $this->user->pass('subscriber');
        $settings = Settings::load();
        $client = $settings->client();
        $local = $this->db->fetchRow($this->db->select('password')->from('table.users')->where('uid = ?', $this->user->uid));
        $hash = (string) ($local['password'] ?? '');
        $password = $this->text('local_password');
        $valid = str_starts_with($hash, '$P$')
            ? (new PasswordHash(8, true))->checkPassword($password, $hash)
            : Common::hashValidate($password, $hash);
        if ($client === null || !$valid) {
            $this->fail('本站密码不正确，或 UCenter 尚未配置。', $this->options->profileUrl);
        }
        try {
            $profile = $client->login(trim($this->text('name')), $this->text('password'));
            if ($profile === null) {
                $this->fail('UCenter 用户名或密码无效。', $this->options->profileUrl);
            }
            if ($this->accounts()->localUid($client->instance(), $profile['uid']) !== (int) $this->user->uid) {
                $this->accounts()->bind($client->instance(), $profile, (int) $this->user->uid);
            }
        } catch (RuntimeException $error) {
            $this->fail($error->getMessage(), $this->options->profileUrl);
        } catch (DbException) {
            $this->fail('账号已存在绑定，或本站暂时无法保存绑定。', $this->options->profileUrl);
        }
        Notice::alloc()->set('UCenter 账号已绑定。', 'success');
        $this->redirect303($this->options->profileUrl);
    }

    private function updateProfile(): void
    {
        $client = Settings::load()->client();
        if ($client !== null && $this->user->hasLogin()
            && $this->accounts()->remoteUid($client->instance(), (int) $this->user->uid) !== null
            && ($this->request->is('do=password') || ($this->request->is('do=profile') && trim($this->text('mail')) !== $this->user->mail))) {
            $this->security->protect();
            $this->fail('请在个人资料页的 UCenter 账号区管理登录密码和邮箱。', $this->options->profileUrl);
        }
        NativeProfile::alloc()->action();
    }

    private function logout(): void
    {
        $settings = Settings::load();
        $client = $settings->client();
        if ($client === null || !$this->user->hasLogin()
            || $this->accounts()->remoteUid($client->instance(), (int) $this->user->uid) === null) {
            NativeLogout::alloc()->action();
            return;
        }
        $this->security->protect();
        $this->logoutLocal();
        $destination = $this->siteDestination($this->request->getReferer() ?? '', $this->options->index);
        $this->synchronize($settings, $client, null, $destination);
    }

    public function receive(): void
    {
        $settings = Settings::load();
        $code = $this->text('code');
        $message = $this->request->isGet() ? Protocol::message($code, $settings->secret(), $this->request->get('time'), time()) : null;
        $this->response->setHeader('Cache-Control', 'no-store')->setHeader('Referrer-Policy', 'no-referrer');
        if ($message === null) {
            $this->deny();
        }
        if ($message['action'] === 'test') {
            $this->response->throwContent('1', 'text/plain');
        }
        $origin = Protocol::origin($this->request->getReferer() ?? '');
        $peer = $origin === null ? null : ($settings->callbacks[$origin] ?? null);
        $path = $peer === null ? null : Protocol::returnPath($this->request->get('return_path'), $peer);
        $client = $settings->client();
        $accounts = $this->accounts();
        if ($path === null) {
            $this->deny();
        }
        if ($client === null || !$accounts->claim($code)) {
            $this->skipOrDeny($origin, $path);
        }
        $activeUid = $this->user->hasLogin() ? (int) $this->user->uid : null;
        $boundUid = $activeUid === null ? null : $accounts->remoteUid($client->instance(), $activeUid);
        if ($message['action'] === 'synlogout') {
            if ($activeUid !== null && $boundUid === null) {
                $this->skipOrDeny($origin, $path);
            }
            if ($boundUid !== null) {
                $this->logoutLocal();
            }
        } elseif ($activeUid !== null && $boundUid !== $message['uid']) {
            $this->skipOrDeny($origin, $path);
        } elseif ($activeUid === null) {
            try {
                $profile = $client->profile($message['uid']);
                if ($profile === null || !$this->user->simpleLogin(
                    $accounts->resolve($client->instance(), $profile, $settings->values['default_group']), false
                )) {
                    $this->skipOrDeny($origin, $path);
                }
            } catch (RuntimeException | DbException) {
                $this->skipOrDeny($origin, $path);
            }
        }
        $this->redirect303(\AIHUCenterSyncProgress::report($origin, $path, 'done', (string) $this->options->title));
    }

    public function avatar(): void
    {
        $hash = strtolower($this->text('hash'));
        if (!preg_match('/^[0-9a-f]{32}$/D', $hash)) {
            throw new Exception('头像不存在。', 404);
        }
        $size = min(2048, Protocol::positive($this->request->get('s')) ?? 40);
        $client = Settings::load()->client();
        $uid = $client === null ? null : $this->accounts()->remoteAvatar($client->instance(), $hash);
        $url = $uid === null ? 'https://secure.gravatar.com/avatar/' . $hash . '?s=' . $size : $client->avatar($uid, $size);
        $this->response->setHeader('Referrer-Policy', 'no-referrer')->redirect($url);
    }

    private function synchronize(
        Settings $settings, Client $client, ?int $uid, string $destination, ?string $username = null,
    ): void {
        $id = Protocol::positive($settings->values['legacy_app_id']);
        if ($id !== null && $settings->callbacks !== []) {
            try {
                $targets = Protocol::targets($client->sync($id, $uid), $settings->callbacks);
                if ($targets !== []) {
                    $flow = new SyncFlow(Db::get());
                    $progress = \AIHUCenterSyncProgress::begin(
                        Protocol::origin($this->options->siteUrl) ?? $this->options->siteUrl,
                        (string) $this->options->title,
                        $settings->callbacks,
                        $targets,
                        $uid === null ? null : ($username ?? (string) $this->user->name),
                    );
                    $token = $flow->start($targets, $destination, $progress);
                }
            } catch (RuntimeException | DbException) {
                $token = null;
            }
            if (isset($token)) {
                $this->redirect303(SyncFlow::PATH . '?flow=' . $token);
            }
            Notice::alloc()->set('本站会话已更新，跨站同步暂未完成。', 'notice');
        }
        $this->redirect303($destination);
    }

    public function continueSync(): void
    {
        $this->response->setHeader('Cache-Control', 'no-store')->setHeader('Referrer-Policy', 'origin');
        $flow = new SyncFlow(Db::get());
        $state = $flow->take($this->text('flow'));
        if ($state === null) {
            $this->redirect303($this->options->index);
        }
        if ($state['expires'] <= time()) {
            $this->redirect303($state['destination']);
        }
        $target = array_shift($state['targets']);
        if (!isset($state['progress']) && $target === null) {
            $this->redirect303($state['destination']);
        }
        $progress = [];
        if (isset($state['progress'])) {
            \AIHUCenterSyncProgress::consume($state['progress'], $this->request->get('uc_result'), $this->request->get('uc_site'));
            $progress = \AIHUCenterSyncProgress::next($state['progress'], $target);
        }
        if ($target === null) {
            $target = $state['destination'];
        } else {
            $path = SyncFlow::PATH . '?flow=' . $flow->save($state);
            $target .= '&' . http_build_query(['return_path' => $path, '_ucenter_direct' => '1'], '', '&', PHP_QUERY_RFC3986);
        }
        $background = Settings::load()->syncBackground();
        $title = (string) $this->options->title;
        $this->response->throwCallback(static function () use ($target, $background, $title, $progress, $state): void {
            Views::hop($target, $background, $title, $progress, $state['destination']);
        });
    }

    private function skipOrDeny(string $origin, string $path): never
    {
        if ($this->request->get('_ucenter_direct') === '1' && Protocol::continuation($path)) {
            $this->redirect303(\AIHUCenterSyncProgress::report($origin, $path, 'failed', (string) $this->options->title));
        }
        $this->deny();
    }

    private function logoutLocal(): void
    {
        $this->user->logout();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    private function siteDestination(string $destination, string $default): string
    {
        $local = Protocol::origin($this->options->siteUrl);
        if ($local === null || Protocol::origin($destination) !== $local) {
            return $default;
        }
        $path = parse_url($destination, PHP_URL_PATH) ?: '/';
        $query = parse_url($destination, PHP_URL_QUERY);
        $path .= $query === null ? '' : '?' . $query;
        $path = Protocol::returnPath($path, $local . '/api/typecho-sync');
        return $path === null ? $default : $local . $path;
    }

    private function accounts(): Accounts
    {
        return new Accounts($this->db);
    }

    private function text(string $name): string
    {
        $value = $this->request->get($name);
        return is_string($value) ? $value : '';
    }

    private function requirePost(): void
    {
        if (!$this->request->isPost()) {
            throw new Exception('此操作需要表单提交。', 405);
        }
        $this->security->protect();
    }

    private function redirect303(string $url): never
    {
        $this->response->setStatus(303)->setHeader('Location', $url)->throwContent('');
        exit;
    }

    private function fail(string $error, string $redirect): never
    {
        Notice::alloc()->set($error, 'error');
        $this->redirect303($redirect);
    }

    private function deny(): never
    {
        $this->response->setStatus(403)->throwContent('-1', 'text/plain');
        exit;
    }
}
