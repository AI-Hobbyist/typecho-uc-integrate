<?php

declare(strict_types=1);

namespace TypechoPlugin\UCenterIntegration;

use DOMDocument;

final class Protocol
{
    public static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || !filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        $port = $parts['port'] ?? 443;
        return 'https://' . strtolower($parts['host']) . ($port === 443 ? '' : ':' . $port);
    }

    public static function endpoint(string $url, bool $withQuery = false): ?string
    {
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return null;
        }
        $origin = self::origin($url);
        $path = parse_url($url, PHP_URL_PATH);
        if ($origin === null || !is_string($path) || !preg_match('#^/[A-Za-z0-9._~/-]+$#D', $path)
            || str_contains($path, '//') || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path)
            || (!$withQuery && parse_url($url, PHP_URL_QUERY) !== null)) {
            return null;
        }
        return $origin . $path;
    }

    public static function callbacks(string $config): ?array
    {
        $callbacks = [];
        foreach (preg_split('/\R/', $config) as $row) {
            $row = trim($row);
            if ($row === '') {
                continue;
            }
            $url = self::endpoint($row);
            $origin = $url === null ? null : self::origin($url);
            if ($origin === null || isset($callbacks[$origin])) {
                return null;
            }
            $callbacks[$origin] = $url;
        }
        return $callbacks;
    }

    public static function returnPath(mixed $value, string $endpoint): ?string
    {
        if (!is_string($value) || !str_starts_with($value, '/') || strlen($value) > 2000) {
            return null;
        }
        $decoded = rawurldecode($value);
        $path = parse_url($decoded, PHP_URL_PATH);
        if (!is_string($path) || str_starts_with($decoded, '//') || str_contains($decoded, '\\')
            || preg_match('/[\x00-\x1f\x7f]/', $decoded) || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path)
            || $path === parse_url($endpoint, PHP_URL_PATH)) {
            return null;
        }
        return $value;
    }

    public static function targets(string $markup, array $callbacks): array
    {
        if ($markup === '' || $callbacks === []) {
            return [];
        }
        $document = new DOMDocument();
        if (!$document->loadHTML($markup, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return [];
        }
        $targets = [];
        foreach ($document->getElementsByTagName('script') as $script) {
            $source = $script->getAttribute('src');
            $origin = self::origin($source);
            if ($origin === null || !isset($callbacks[$origin]) || self::endpoint($source, true) !== $callbacks[$origin]) {
                continue;
            }
            parse_str(parse_url($source, PHP_URL_QUERY) ?? '', $params);
            if (!is_string($params['code'] ?? null) || $params['code'] === '' || self::positive($params['time'] ?? null) === null) {
                continue;
            }
            $targets[$callbacks[$origin]] ??= $callbacks[$origin] . '?' . http_build_query([
                'code' => $params['code'], 'time' => $params['time'],
            ], '', '&', PHP_QUERY_RFC3986);
        }
        $ordered = [];
        foreach ($callbacks as $endpoint) {
            if (isset($targets[$endpoint])) {
                $ordered[] = $targets[$endpoint];
            }
        }
        return $ordered;
    }

    public static function continuation(string $path): bool
    {
        return preg_match('~^/(?:api/ucenter-sync-next\?flow=[a-f0-9]{32,48}|user/ucenter/sync/next/[a-f0-9]{32}|api/discuz-sync-next\.php)$~D', $path) === 1;
    }

    public static function positive(mixed $value): ?int
    {
        $value = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
        return $value !== false && $value > 0 ? $value : null;
    }

    public static function message(string $code, string $key, mixed $queryTime, int $now): ?array
    {
        if ($key === '' || strlen($code) > 4096 || !preg_match('/^[a-f0-9]{4}[A-Za-z0-9+\/]+$/iD', $code)) {
            return null;
        }
        $data = base64_decode(substr($code, 4), true);
        if ($data === false || strlen($data) <= 26 || rtrim(base64_encode($data), '=') !== substr($code, 4)) {
            return null;
        }
        $hash = md5($key);
        $keyA = md5(substr($hash, 0, 16));
        $keyB = md5(substr($hash, 16));
        $stream = $keyA . md5($keyA . substr($code, 0, 4));
        $box = range(0, 255);
        $j = 0;
        for ($i = 0; $i < 256; $i++) {
            $j = ($j + $box[$i] + ord($stream[$i % strlen($stream)])) % 256;
            [$box[$i], $box[$j]] = [$box[$j], $box[$i]];
        }
        $plain = '';
        $i = $j = 0;
        for ($position = 0, $length = strlen($data); $position < $length; $position++) {
            $i = ($i + 1) % 256;
            $j = ($j + $box[$i]) % 256;
            [$box[$i], $box[$j]] = [$box[$j], $box[$i]];
            $plain .= $data[$position] ^ chr($box[($box[$i] + $box[$j]) % 256]);
        }
        $expiry = substr($plain, 0, 10);
        $payload = substr($plain, 26);
        if (!ctype_digit($expiry) || ((int) $expiry !== 0 && (int) $expiry <= $now)
            || !hash_equals(substr(md5($payload . $keyB), 0, 16), substr($plain, 10, 16))) {
            return null;
        }
        parse_str($payload, $params);
        $time = self::positive($params['time'] ?? null);
        $action = $params['action'] ?? null;
        if ($time === null || abs($now - $time) > 60 || !in_array($action, ['test', 'synlogin', 'synlogout'], true)
            || ($action !== 'test' && self::positive($queryTime) !== $time)) {
            return null;
        }
        $uid = self::positive($params['uid'] ?? null);
        return $action === 'synlogin' && $uid === null ? null : ['action' => $action, 'uid' => $uid];
    }
}
