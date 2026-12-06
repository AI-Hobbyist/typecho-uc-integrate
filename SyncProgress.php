<?php

declare(strict_types=1);

final class AIHUCenterSyncProgress
{
    public static function begin(string $origin, string $title, array $peers, array $targets, ?string $username): array
    {
        $sites = [$origin => ['name' => $title, 'status' => 'done', 'origin' => $origin]];
        $activePeers = array_map(self::origin(...), $targets);
        foreach ($peers as $peer) {
            $peerOrigin = self::origin($peer);
            $sites[$peerOrigin] ??= [
                'name' => (string) parse_url($peer, PHP_URL_HOST),
                'status' => in_array($peerOrigin, $activePeers, true) ? 'pending' : 'unconfirmed',
                'origin' => $peerOrigin,
            ];
        }
        return ['sites' => $sites, 'active' => null, 'username' => $username];
    }

    public static function consume(array &$progress, mixed $result, mixed $name): void
    {
        $active = $progress['active'];
        if ($active === null || !isset($progress['sites'][$active])) {
            return;
        }
        $progress['sites'][$active]['status'] = in_array($result, ['done', 'failed'], true) ? $result : 'unconfirmed';
        if (is_string($name) && strlen($name) <= 400 && trim($name) !== ''
            && !preg_match('/[\x00-\x1f\x7f]/', $name)) {
            $progress['sites'][$active]['name'] = $name;
        }
        $progress['active'] = null;
    }

    public static function next(array &$progress, ?string $target): array
    {
        $progress['active'] = $target === null ? null : self::origin($target);
        $keys = array_keys($progress['sites']);
        $active = array_search($progress['active'], $keys, true);
        return [
            'sites' => array_values($progress['sites']),
            'active' => $active === false ? null : $active,
            'username' => $progress['username'],
            'finished' => $target === null,
        ];
    }

    public static function continuation(string $path): bool
    {
        return preg_match('~^/(?:api/ucenter-sync-next\?flow=[a-f0-9]{32,48}|user/ucenter/sync/next/[a-f0-9]{32}|api/discuz-sync-next\.php)$~D', $path) === 1;
    }

    public static function report(string $origin, string $path, string $status, string $siteName): string
    {
        if (!self::continuation($path)) {
            return $origin.$path;
        }
        $separator = str_contains($path, '?') ? '&' : '?';
        return $origin.$path.$separator.http_build_query(
            ['uc_result' => $status, 'uc_site' => $siteName], '', '&', PHP_QUERY_RFC3986
        );
    }

    public static function page(
        string $template, string $target, string $destination, string $title, string $background, array $progress
    ): string {
        $json = json_encode($progress, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $logout = array_key_exists('username', $progress) && $progress['username'] === null;
        $username = $progress['username'] ?? '';
        if ($progress['finished'] ?? false) {
            [$heading, $description, $button] = $logout
                ? ['退出同步已结束', '已处理关联站点的退出请求。', '返回原页面']
                : ['登录同步已结束', '已处理关联站点的登录请求。', '进入站点'];
        } elseif ($logout) {
            [$heading, $description, $button] = ['正在同步退出登录', '正在为您退出关联站点的登录会话，请稍候。', '继续退出'];
        } else {
            $heading = $username === '' ? '正在同步登录' : '您好，'.$username;
            $description = '正在为您建立关联站点的登录会话，请稍候。';
            $button = '继续同步';
        }
        return strtr(file_get_contents($template), array_map(
            static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            [
                '__TARGET__' => $target, '__RETURN__' => $destination, '__SITE_NAME__' => $title,
                '__BACKGROUND__' => $background, '__UCENTER_PROGRESS__' => $json,
                '__HEADING__' => $heading, '__DESCRIPTION__' => $description, '__BUTTON__' => $button,
            ],
        ));
    }

    public static function origin(string $url): string
    {
        $parts = parse_url($url);
        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
