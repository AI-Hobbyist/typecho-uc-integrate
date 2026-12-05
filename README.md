# Typecho World UCenter 插件

将 Typecho World 接入 UCenter 的统一账号，同时使用 Typecho 原生会话和权限。适用 Typecho World 2.0.0、PHP 8.3 或以上版本，需要 `curl`、`dom`、`mbstring` 和 `openssl` 扩展。

## 安装与配置

1. 解压 GitHub 下载的 ZIP，把 `typecho-uc-integrate-main` 目录改名为 `UCenterIntegration`，再上传到站点的 `usr/plugins/`。保留目录名的大小写，确认入口为 `usr/plugins/UCenterIntegration/Plugin.php`。打开 Typecho 后台「应用中心 → 插件」，启用「UCenter 整合」，进入插件设置。
2. 在 UCenter 配置 Typecho 的 REST 应用，授权 `/user/login` 和 `/user/get_user`。站内注册需要 `/user/register`，跨站同步需要 `/user/synlogin` 和 `/user/synlogout`。将 REST AppID 和 Secret 填入 Typecho 插件设置。已保存的 Secret 不回显，留空保存会保留现值。
3. 在 UCenter 新增 Typecho 的传统应用，填 Typecho 站点 HTTPS 地址，将**通信密钥设成同一个 REST Secret**，开启同步并将传统应用 ID 填回插件。接口文件名填 `typecho-sync`。反向代理应将 `/api/typecho-sync` 交给 Typecho 前端控制器，由插件路由处理。
4. 在「同步回调 URL」中每行输入一个完整 HTTPS 回调。Typecho 按列表顺序逐站访问 UCenter 返回的匹配回调，最后返回博客。各对端的回调列表也要登记本 Typecho 的完整回调 URL。

```text
https://skin.example.com/api/bs-sync
https://account.example.com/api/aih-uc-sync
```

空列表关闭跨站同步。UCenter 登录仍可建立本站会话。公开回调地址可为 `https://blog.example.com/api/typecho-sync`。通过 UCenter 应用管理测试通信，正确签名的 `action=test` 应得到 HTTP 200 和纯文本 `1`。

## 登录、注册与个人资料

- UCenter 登录成功后，按远端 UID 查找已绑定的 Typecho 账号。新建本地账号时默认分为「订阅者」，也可配置「贡献者」或「编辑」。已有账号的权限由 Typecho 后台继续管理。同名或同邮箱的本地账号需要先用原密码登录，在个人资料页确认绑定。
- 本地管理员可使用登录页的「本地登录」，也可直接访问 `/admin/login.php?ucenter_local=1`，子目录部署时带上实际前缀。
- 启用「通过外部链接注册」后，注册入口直达配置地址，默认 `https://u.ai-hobbyist.com/register`。完成外部注册后可以回 Typecho 用新账号登录。关闭此设置时，Typecho 开放注册的站点使用插件的站内 UCenter 注册表单。
- 已绑定账号在 Typecho 个人资料页显示 UCenter UID 和账号管理入口。统一密码、邮箱和头像在用户中心管理。头像读取 UCenter 的公开头像接口。配置了其他 Gravatar 前缀的站点继续使用已有头像地址设置。
- 入站登出只清理 UCenter 绑定账号的本站会话。出站同步失败时，已完成的本站会话操作仍然生效。皮肤站中继对未绑定皮肤站的账号适用皮肤站现有规则。

## 验证与升级

由 1.0.1 升级时，覆盖插件文件后打开插件设置并保存一次，以登记 `/api/ucenter-sync-next` 路由。已有 Secret 留空即可保留。博客伪静态需将该路由同样交给 Typecho 前端控制器，并保留查询参数。

1.0.3 修复 1.0.2 在发起跨站同步及进入续接路由时的 PHP 500 错误。若 `/index.php/api/ucenter-sync-next` 可以打开，而 `/api/ucenter-sync-next` 返回 404，在 Nginx 博客虚拟主机补上以下规则。正常访问不带流程令牌的续接地址时，插件返回 303 到博客首页。

```nginx
location = /api/ucenter-sync-next {
    rewrite ^ /index.php/api/ucenter-sync-next last;
}
```

如果启用时显示 `500 Server Error`，且地址栏的启用参数是 `activate=typecho-uc-integrate-main`，先在服务器上把插件目录改名为 `UCenterIntegration`。然后返回插件列表刷新，再点击启用。

从 1.0.0 升级时，将 UCenter 后台的 Typecho 传统应用通信密钥改成插件已有的 REST Secret。替换插件文件并对齐密钥后，用 UCenter 应用管理验证通信。插件从 1.0.1 起使用已有的 REST Secret 验签，旧的独立通信密钥不再生效。

依次检查本站密码登录、新用户分组、旧账号绑定、注册链接及头像。用已绑定的测试账号从 Typecho 和现有对端分别发起登录与退出，确认浏览器回到发起站且目标站会话相应更新。测试错误签名、过期消息、重复消息和回跳到回调地址的情况。

停用插件会移除它注册的动作和路由。本地用户、账号绑定和加密的 UCenter 密钥会保留，重新启用后需确认插件设置。备份 Typecho 的数据库和站点配置，升级前记录现有回调配置。
