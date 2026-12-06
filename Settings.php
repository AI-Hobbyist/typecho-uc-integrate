<?php

declare(strict_types=1);

namespace TypechoPlugin\UCenterIntegration;

use RuntimeException;
use Typecho\Db;
use Typecho\Plugin\Exception;
use Utils\Helper;
use Widget\Plugins\Edit;

final class Settings
{
    public const NAME = 'UCenterIntegration';
    public const DEFAULT_REGISTER_URL = 'https://u.ai-hobbyist.com/register';
    public const DEFAULT_ACCOUNT_URL = 'https://u.ai-hobbyist.com/user';
    public const GROUPS = ['subscriber', 'contributor', 'editor'];
    private const CREDENTIAL_KEY = 'ucenter_integration_credentials';

    public readonly array $callbacks;

    private function __construct(public readonly array $values, private readonly string $secret)
    {
        $this->callbacks = Protocol::callbacks($values['callback_urls']) ?? [];
    }

    public static function defaults(): array
    {
        return [
            'ucenter_url' => '', 'rest_app_id' => '', 'legacy_app_id' => '', 'callback_urls' => '', 'sync_background' => '',
            'register_external' => '0', 'register_url' => self::DEFAULT_REGISTER_URL,
            'account_url' => self::DEFAULT_ACCOUNT_URL, 'default_group' => 'subscriber',
        ];
    }

    public static function load(): self
    {
        try {
            $config = Helper::options()->plugin(self::NAME);
            $values = [];
            foreach (self::defaults() as $key => $default) {
                $values[$key] = (string) ($config[$key] ?? $default);
            }
        } catch (Exception) {
            $values = self::defaults();
        }
        return new self($values, self::loadSecret());
    }

    public function syncBackground(): string
    {
        $options = Helper::options();
        $pluginPath = (string) parse_url($options->pluginUrl, PHP_URL_PATH);
        return self::backgroundPath($this->values['sync_background'], $options->siteUrl)
            ?? rtrim($pluginPath, '/').'/'.self::NAME.'/img/ucenter-sync-portrait-v2.jpg';
    }

    public static function backgroundPath(string $value, string $base): ?string
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > 2048 || str_starts_with($value, '//')
            || str_contains($value, '\\') || preg_match('/[\x00-\x20\x7f]/', $value)) {
            return null;
        }
        $parts = parse_url($value);
        if ($parts === false || empty($parts['path']) && empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        if (isset($parts['scheme'])) {
            return strtolower($parts['scheme']) === 'https' && !empty($parts['host'])
                && filter_var($value, FILTER_VALIDATE_URL) !== false ? $value : null;
        }
        return str_starts_with($value, '/') ? $value : rtrim($base, '/').'/'.$value;
    }

    public function client(): ?Client
    {
        if ($this->values['ucenter_url'] === '' || $this->values['rest_app_id'] === '' || $this->secret === '') {
            return null;
        }
        return new Client($this->values['ucenter_url'], $this->values['rest_app_id'], $this->secret);
    }

    public function secret(): string
    {
        return $this->secret;
    }

    public static function save(array $input, bool $initial): void
    {
        if ($initial) {
            Edit::configPlugin(self::NAME, self::defaults());
            return;
        }
        $values = [];
        foreach (self::defaults() as $key => $default) {
            $values[$key] = is_scalar($input[$key] ?? null) ? trim((string) $input[$key]) : $default;
        }
        $values['ucenter_url'] = rtrim($values['ucenter_url'], '/');
        if (str_ends_with($values['ucenter_url'], '/api')) {
            $values['ucenter_url'] = substr($values['ucenter_url'], 0, -4);
        }
        $values['register_url'] = $values['register_url'] ?: self::DEFAULT_REGISTER_URL;
        $values['account_url'] = $values['account_url'] ?: self::DEFAULT_ACCOUNT_URL;
        foreach (['ucenter_url', 'register_url', 'account_url'] as $field) {
            if (Protocol::origin($values[$field]) === null || parse_url($values[$field], PHP_URL_QUERY) !== null) {
                throw new Exception('UCenter 及用户中心地址须为有效的 HTTPS URL。');
            }
        }
        if (!ctype_digit($values['rest_app_id']) || strlen($values['rest_app_id']) > 20
            || ($values['legacy_app_id'] !== '' && Protocol::positive($values['legacy_app_id']) === null)
            || !in_array($values['default_group'], self::GROUPS, true)) {
            throw new Exception('请检查 REST AppID、传统应用 ID 及默认用户组。');
        }
        $callbacks = Protocol::callbacks($values['callback_urls']);
        if ($callbacks === null) {
            throw new Exception('回调列表须为完整 HTTPS URL，每个来源一条。');
        }
        if ($values['sync_background'] !== '' && self::backgroundPath($values['sync_background'], Helper::options()->siteUrl) === null) {
            throw new Exception('背景地址须为 HTTPS URL 或站点相对路径。');
        }
        $secret = $input['rest_secret'] ?? '';
        $secret = is_string($secret) && $secret !== '' ? $secret : self::loadSecret();
        if ($secret === '' || ($callbacks !== [] && $values['legacy_app_id'] === '')) {
            throw new Exception('请填写 REST Secret。启用跨站同步时还需填写传统应用 ID。');
        }
        self::saveSecret($secret);
        $values['callback_urls'] = implode("\n", $callbacks);
        Edit::configPlugin(self::NAME, $values);
    }

    private static function loadSecret(): string
    {
        $db = Db::get();
        $row = $db->fetchRow($db->select('value')->from('table.options')
            ->where('name = ? AND user = ?', self::CREDENTIAL_KEY, 0)->limit(1));
        if (empty($row['value'])) {
            return '';
        }
        $envelope = base64_decode($row['value'], true);
        if ($envelope === false || strlen($envelope) <= 28) {
            throw new RuntimeException('插件保存的 UCenter 密钥格式无效。');
        }
        $plain = openssl_decrypt(substr($envelope, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA,
            substr($envelope, 0, 12), substr($envelope, 12, 16));
        $decoded = $plain === false ? null : json_decode($plain, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('无法使用当前 Typecho 站点密钥读取 UCenter 密钥。');
        }
        return is_string($decoded['rest_secret'] ?? null) ? $decoded['rest_secret'] : '';
    }

    private static function saveSecret(string $secret): void
    {
        $iv = random_bytes(12);
        $encrypted = openssl_encrypt(json_encode(['rest_secret' => $secret], JSON_THROW_ON_ERROR), 'aes-256-gcm', self::key(),
            OPENSSL_RAW_DATA, $iv, $tag);
        if ($encrypted === false) {
            throw new Exception('无法保存 UCenter 密钥。');
        }
        $value = base64_encode($iv . $tag . $encrypted);
        $db = Db::get();
        $where = $db->sql()->where('name = ? AND user = ?', self::CREDENTIAL_KEY, 0);
        if ($db->fetchRow($db->select('name')->from('table.options')->where('name = ? AND user = ?', self::CREDENTIAL_KEY, 0))) {
            $db->query($where->update('table.options')->rows(['value' => $value]));
        } else {
            $db->query($db->insert('table.options')->rows(['name' => self::CREDENTIAL_KEY, 'user' => 0, 'value' => $value]));
        }
    }

    private static function key(): string
    {
        return hash('sha256', 'Typecho UCenter credentials:' . Helper::options()->secret, true);
    }
}
