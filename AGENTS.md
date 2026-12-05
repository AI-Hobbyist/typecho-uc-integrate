# Typecho UCenter 插件约束

- Typecho 的 REST 请求签名和传统回调验签必须复用同一个 REST Secret。仅提供一个 Secret 配置项。UCenter 后台的 Typecho 传统应用通信密钥必须填写相同的值。
- 修改认证或设置时，用定向模拟验证同一 Secret 可用于 REST 签名与传统回调验签，且旧的独立通信密钥不能通过验签。部署和升级步骤见 [README.md](README.md)。
