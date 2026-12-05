<?php

declare(strict_types=1);

namespace TypechoPlugin\UCenterIntegration;

use Typecho\Widget\Helper\Form;
use Typecho\Widget\Helper\Form\Element\Password;
use Typecho\Widget\Helper\Form\Element\Radio;
use Typecho\Widget\Helper\Form\Element\Select;
use Typecho\Widget\Helper\Form\Element\Text;
use Typecho\Widget\Helper\Form\Element\Textarea;

final class Views
{
    public static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    public static function config(Form $form, array $defaults): void
    {
        $stringDefault = static function (string $key, string $fallback = '') use ($defaults): string {
            if (!array_key_exists($key, $defaults) || $defaults[$key] === null) {
                return $fallback;
            }

            return (string) $defaults[$key];
        };

        $form->addInput(new Text(
            'ucenter_url',
            null,
            $stringDefault('ucenter_url'),
            'UCenter 服务地址',
            '填写 UCenter 根地址（例如 https://uc.example.com），用于认证与账户跳转。'
        ));

        $form->addInput(new Text(
            'rest_app_id',
            null,
            $stringDefault('rest_app_id'),
            'REST 应用 ID',
            'UCenter REST 接口分配的应用标识。'
        ));

        $form->addInput(new Password(
            'rest_secret',
            null,
            '',
            'REST 应用密钥',
            '用于 REST 接口签名校验。留空则保留当前已保存的密钥。'
        ));

        $form->addInput(new Text(
            'legacy_app_id',
            null,
            $stringDefault('legacy_app_id'),
            '传统通信应用 ID',
            '兼容旧版 UCenter 协议时使用的应用 ID，不需要时可留空。'
        ));

        $form->addInput(new Password(
            'legacy_key',
            null,
            '',
            '传统通信密钥',
            '旧版 UCenter 协议通信密钥。留空则保留当前已保存的密钥。'
        ));

        $form->addInput(new Textarea(
            'callback_urls',
            null,
            $stringDefault('callback_urls'),
            '允许的回调地址',
            '每行一个完整 HTTPS 回调 URL，按顺序选择；皮肤站地址可省略。'
        ));

        $registerExternal = $stringDefault('register_external', '0') === '1' ? '1' : '0';
        $form->addInput(new Radio(
            'register_external',
            [
                '0' => '使用本站注册页',
                '1' => '跳转到外部注册页',
            ],
            $registerExternal,
            '注册方式',
            '选择新用户注册入口。启用外部注册时，将引导用户前往下方配置的注册地址。'
        ));

        $form->addInput(new Text(
            'register_url',
            null,
            $stringDefault('register_url'),
            '外部注册地址',
            '当注册方式设为外部注册时展示的注册页面链接。'
        ));

        $form->addInput(new Text(
            'account_url',
            null,
            $stringDefault('account_url'),
            'UCenter 账户中心地址',
            '已绑定用户在个人资料页点击管理密码、头像与邮箱时跳转的地址。'
        ));

        $allowedGroups = [
            'subscriber' => '订阅者 (subscriber)',
            'contributor' => '贡献者 (contributor)',
            'editor' => '编辑 (editor)',
        ];
        $defaultGroup = $stringDefault('default_group', 'subscriber');
        if (!array_key_exists($defaultGroup, $allowedGroups)) {
            $defaultGroup = 'subscriber';
        }

        $form->addInput(new Select(
            'default_group',
            $allowedGroups,
            $defaultGroup,
            '新用户默认用户组',
            '首次通过 UCenter 登录或注册创建本地账号时分配的默认角色。'
        ));
    }

    public static function registration(string $submitUrl, string $loginUrl): void
    {
        $escapedSubmitUrl = self::escape($submitUrl);
        $escapedLoginUrl = self::escape($loginUrl);

        echo <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>注册账号</title>
    <style>
        :root {
            color-scheme: light;
            --bg: #f6f6f3;
            --card: #ffffff;
            --border: #d9d9d6;
            --text: #333333;
            --muted: #666666;
            --accent: #467b96;
            --accent-hover: #3c6a81;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 32px 16px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", "PingFang SC", "Hiragino Sans GB", "Microsoft YaHei", sans-serif;
            background: var(--bg);
            color: var(--text);
            line-height: 1.5;
        }
        .uc-wrap {
            max-width: 400px;
            margin: 24px auto;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 4px;
            padding: 24px;
        }
        h1 {
            margin: 0 0 8px;
            font-size: 20px;
            font-weight: 600;
        }
        .uc-desc {
            margin: 0 0 20px;
            font-size: 13px;
            color: var(--muted);
        }
        .uc-field {
            margin-bottom: 14px;
        }
        .uc-field label {
            display: block;
            margin-bottom: 6px;
            font-size: 13px;
            font-weight: 600;
        }
        .uc-field input {
            width: 100%;
            padding: 8px 10px;
            font-size: 14px;
            border: 1px solid var(--border);
            border-radius: 3px;
            background: #fff;
            color: var(--text);
        }
        .uc-field input:focus {
            outline: none;
            border-color: var(--accent);
        }
        .uc-submit {
            width: 100%;
            margin-top: 6px;
            padding: 9px 14px;
            font-size: 14px;
            font-weight: 600;
            color: #fff;
            background: var(--accent);
            border: 0;
            border-radius: 3px;
            cursor: pointer;
        }
        .uc-submit:hover {
            background: var(--accent-hover);
        }
        .uc-footer {
            margin-top: 16px;
            padding-top: 14px;
            border-top: 1px solid #ecece9;
            font-size: 13px;
            color: var(--muted);
            text-align: center;
        }
        .uc-footer a {
            color: var(--accent);
            text-decoration: none;
        }
        .uc-footer a:hover {
            text-decoration: underline;
        }
    </style>
</head>
<body>
    <main class="uc-wrap">
        <h1>注册账号</h1>
        <p class="uc-desc">填写以下信息以创建关联的 UCenter 账号。</p>
        <form method="post" action="{$escapedSubmitUrl}">
            <div class="uc-field">
                <label for="uc-reg-name">用户名</label>
                <input id="uc-reg-name" name="name" type="text" autocomplete="username" required>
            </div>
            <div class="uc-field">
                <label for="uc-reg-mail">电子邮箱</label>
                <input id="uc-reg-mail" name="mail" type="email" autocomplete="email" required>
            </div>
            <div class="uc-field">
                <label for="uc-reg-password">密码</label>
                <input id="uc-reg-password" name="password" type="password" autocomplete="new-password" required>
            </div>
            <div class="uc-field">
                <label for="uc-reg-confirm">确认密码</label>
                <input id="uc-reg-confirm" name="confirm" type="password" autocomplete="new-password" required>
            </div>
            <button type="submit" class="uc-submit">注册</button>
        </form>
        <div class="uc-footer">
            已有账号？<a href="{$escapedLoginUrl}">返回登录</a>
        </div>
    </main>
</body>
</html>
HTML;
    }

    public static function loginLinks(string $localLoginUrl, ?string $externalRegisterUrl): void
    {
        $escapedLocalLoginUrl = self::escape($localLoginUrl);

        echo '<p class="more-link">';
        echo '<a href="' . $escapedLocalLoginUrl . '">使用本地账号登录</a>';
        if ($externalRegisterUrl !== null && $externalRegisterUrl !== '') {
            $escapedRegisterUrl = self::escape($externalRegisterUrl);
            echo ' &bull; <a href="' . $escapedRegisterUrl . '">前往外部注册</a>';
        }
        echo '</p>';
    }

    public static function profile(?int $uid, string $accountUrl, string $bindUrl): void
    {
        echo '<section class="typecho-option-tabs" style="margin-top: 24px; padding-top: 16px; border-top: 1px solid #e9e9e6;">';
        echo '<h3>UCenter 账号关联</h3>';

        if ($uid !== null) {
            $escapedUid = self::escape((string) $uid);
            $escapedAccountUrl = self::escape($accountUrl);

            echo '<p>当前已绑定 UCenter 账号，UID：<strong>' . $escapedUid . '</strong>。</p>';
            echo '<p><a class="btn primary" href="' . $escapedAccountUrl . '">前往 UCenter 管理密码、头像与邮箱</a></p>';
        } else {
            $escapedBindUrl = self::escape($bindUrl);

            echo '<p>当前本地账号尚未绑定 UCenter，填写以下信息完成关联。</p>';
            echo '<form method="post" action="' . $escapedBindUrl . '">';
            echo '<ul class="typecho-option">';
            echo '<li><label class="typecho-label" for="uc-bind-name">UCenter 用户名</label>';
            echo '<input id="uc-bind-name" name="name" type="text" class="text" autocomplete="username" required></li>';
            echo '</ul>';
            echo '<ul class="typecho-option">';
            echo '<li><label class="typecho-label" for="uc-bind-password">UCenter 密码</label>';
            echo '<input id="uc-bind-password" name="password" type="password" class="text" autocomplete="current-password" required></li>';
            echo '</ul>';
            echo '<ul class="typecho-option">';
            echo '<li><label class="typecho-label" for="uc-bind-local-password">本地账号当前密码</label>';
            echo '<input id="uc-bind-local-password" name="local_password" type="password" class="text" autocomplete="current-password" required></li>';
            echo '</ul>';
            echo '<ul class="typecho-option typecho-option-submit">';
            echo '<li><button type="submit" class="btn primary">绑定 UCenter 账号</button></li>';
            echo '</ul>';
            echo '</form>';
        }

        echo '</section>';
    }

    public static function hop(string $target): void
    {
        $escapedTarget = self::escape($target);

        echo <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>正在跳转</title>
</head>
<body>
    <p>正在跳转，如未自动跳转请点击：<a id="uc-hop-link" href="{$escapedTarget}">继续</a></p>
    <noscript>
        <p><a href="{$escapedTarget}">点击此处继续跳转</a></p>
    </noscript>
    <script>
        (function () {
            var link = document.getElementById('uc-hop-link');
            if (link && link.href) {
                window.location.replace(link.href);
            }
        })();
    </script>
</body>
</html>
HTML;
    }
}
