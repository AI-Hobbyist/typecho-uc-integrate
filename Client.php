<?php

declare(strict_types=1);

namespace TypechoPlugin\UCenterIntegration;

use RuntimeException;

final class Client
{
    private ?string $token = null;

    public function __construct(private string $baseUrl, private string $appId, private string $secret)
    {
    }

    public function instance(): string
    {
        return hash('sha256', $this->baseUrl);
    }

    public function login(string $account, string $password): ?array
    {
        $response = $this->json('/user/login', ['username' => $account, 'password' => $password]);
        if ((string) ($response['ret'] ?? '') !== '0' || !is_array($response['data'] ?? null)) {
            throw new RuntimeException('UCenter 登录接口不可用。');
        }
        $uid = Protocol::positive($response['data']['status'] ?? null);
        return $uid === null ? null : self::identity($response['data'], $uid);
    }

    public function profile(int $uid): ?array
    {
        $response = $this->json('/user/get_user', ['username' => $uid, 'isuid' => 1]);
        if ((string) ($response['ret'] ?? '') !== '0') {
            throw new RuntimeException('UCenter 账号查询不可用。');
        }
        $profile = $response['data'] ?? null;
        return is_array($profile) && Protocol::positive($profile['uid'] ?? null) === $uid
            ? self::identity($profile, $uid)
            : null;
    }

    public function register(string $account, string $mail, string $password): ?int
    {
        return Protocol::positive($this->json('/user/register', [
            'username' => $account, 'email' => $mail, 'password' => $password,
        ])['ret'] ?? null);
    }

    public function sync(int $application, ?int $uid): string
    {
        return $uid === null
            ? $this->request('/user/synlogout/' . $application, [])
            : $this->request('/user/synlogin/' . $application, ['uid' => $uid]);
    }

    public function avatar(int $uid, int $size): string
    {
        $variant = $size <= 48 ? 'small' : ($size <= 120 ? 'middle' : 'big');
        return $this->baseUrl . '/avatar.php?' . http_build_query(['uid' => $uid, 'size' => $variant]);
    }

    private static function identity(array $data, int $uid): array
    {
        $name = $data['username'] ?? null;
        $mail = $data['email'] ?? null;
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 32
            || preg_match('/[<>"\'&\x00-\x1f\x7f]/', $name) || !is_string($mail)
            || strlen($mail) > 64 || !filter_var($mail, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('UCenter 账号资料不符合 Typecho 用户要求。');
        }
        return ['uid' => $uid, 'name' => $name, 'mail' => $mail];
    }

    private function json(string $action, array $fields, bool $authenticate = true): array
    {
        $response = json_decode($this->request($action, $fields, $authenticate), true);
        if (!is_array($response)) {
            throw new RuntimeException('UCenter 返回了无法识别的响应。');
        }
        return $response;
    }

    private function request(string $action, array $fields, bool $authenticate = true): string
    {
        if ($authenticate && $this->token === null) {
            $token = $this->json('/token', [], false)['token'] ?? null;
            if (!is_string($token) || $token === '' || preg_match('/[\x00-\x20\x7f]/', $token)) {
                throw new RuntimeException('无法取得 UCenter REST 访问令牌。');
            }
            $this->token = $token;
        }
        $nonce = bin2hex(random_bytes(16));
        $time = time();
        $headers = [
            'Content-Type: application/x-www-form-urlencoded', 'appid: ' . $this->appId,
            'nonce: ' . $nonce, 't: ' . $time, 'sign: ' . base64_encode(hash('sha256', $nonce . $time . $this->secret)),
        ];
        if ($authenticate) {
            $headers[] = 'token: ' . $this->token;
        }
        $curl = curl_init($this->baseUrl . '/api/index.php?' . $action);
        curl_setopt_array($curl, [
            CURLOPT_POST => true, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => http_build_query($fields, '', '&', PHP_QUERY_RFC3986),
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 6, CURLOPT_RETURNTRANSFER => true,
        ]);
        $body = curl_exec($curl);
        if (!is_string($body) || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            throw new RuntimeException('UCenter 通信暂不可用。');
        }
        return $body;
    }
}
