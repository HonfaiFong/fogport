# 02 · 实时通信

Fogport 采用单机 `webman/push`，由一个 Worker 用 `Workerman\Events\Event` 同时处理 WebSocket 连接和内部推送 HTTP 请求。生产环境由反向代理提供 WSS，内部 HTTP API 仅绑定 `127.0.0.1`。

## 建连与私有频道鉴权

1. 客户端连接 `ws(s)://{host}/app/{PUSH_APP_KEY}`，从 `pusher:connection_established` 的 `data` 读取字符串 `socket_id`。
2. 携带 `Authorization: Bearer <access_token>` 请求 `POST /v1/push/auth`，提交 `channel_name=private-user-{user_id}` 与 `socket_id`。请求体接受 JSON 对象和 `application/x-www-form-urlencoded`。每个用户默认每 60 秒可请求 30 次，跨会话共用额度。
3. 成功返回 HTTP 200，响应体为 Pusher 标准顶层 JSON `{"auth":"{app_key}:{signature}"}`。客户端在 `pusher:subscribe` 的 `data` 中传入 `channel` 和 `auth`，收到 `pusher_internal:subscription_succeeded` 即订阅成功。
4. 每次重连都用新的 `socket_id` 请求签名。心跳使用 `pusher:ping` / `pusher:pong`。业务事件由服务端发布，客户端可以取消订阅。

错误统一返回 `{code, message, trace_id, data}`。无效输入返回 400，未登录或已吊销会话返回 401，账号封禁或频道归属不符返回 403，超限返回 429。未配置密钥时鉴权返回 500，显式关闭 WebSocket 时返回 503。

## 推帧与离线判定

- 业务调用 `RealtimePusher::pushToUser($userId, $type, $data)`。事件名为 `$type`，载荷为 `{type, ts, data}`，`ts` 是 Unix 秒级时间戳，空载荷编码为 JSON 对象 `{}`。Pusher 帧外层的 `data` 携带 JSON 字符串，使用 SDK 时由 SDK 解析。
- 不做发送前在线查询：锁定的 webman/push v1.1.1 对无订阅者频道同样返回发布成功，WS 启用且凭据齐备时发布即返回 `true`（= 发布被回环 API 接受，不承诺在线送达）；WebSocket 停用或密钥缺失返回 `false`，调用方可投递离线 Push。发布失败（内部 API 拒绝 / HTTP 异常）抛异常。普通提醒只允许空载荷（如 Chat 的 `CHAT_SYNC_REQUIRED` / `PEER_REVEALED` / `SELF_SYNC_REQUIRED` 与 Notification 的 `NOTIFICATION_SYNC_REQUIRED`），客户端收到帧后统一走业务接口补齐详情；实时事件为尽力投递，客户端重连后通过业务接口补齐状态。`SELF_SYNC_REQUIRED`（已读水位实际推进 / 本人会话偏好实际变化）只推目标本人的私有频道，绝不向对端泄露已读行为或个人设置。
- 连接和订阅状态保存在 Worker 内存中。将来需要跨节点扩容时可替换 `RealtimePusher` 的后端，沿用业务调用契约。

## Identity 踢线联动

会话状态提交到 PostgreSQL 后，`DB::afterCommit()` 才发布 Identity 事件。监听器在用户私有频道发送 `KICKED`，客户端按 `data.sid` 处理。非空时仅匹配会话退出，`null` 时该用户的所有会话退出。推送失败记录 warning，业务请求仍按事务结果响应。

| 操作 | Identity 事件 | `sid` | `reason` |
| --- | --- | --- | --- |
| 单会话退出 | `identity.session_revoked` | 被吊销的会话 ID | `session_revoked` |
| 全端退出 | `identity.user_sessions_revoked` | `null` | `sessions_revoked` |
| 封禁 | `identity.user_sessions_revoked` | `null` | `account_banned` |
| 注销 | `identity.user_sessions_revoked` | `null` | `account_deleted` |

强制鉴权由 PostgreSQL 会话表和 `AuthMiddleware` 执行，适用于 HTTP 请求和新的私有频道签名。`KICKED` 是客户端退出通知，已订阅连接依靠客户端退出、断开连接或心跳超时清理。

## 配置

| 变量 | 默认值与用途 |
| --- | --- |
| `WS_ENABLED` | `true`。设置为 `false` 停止提供 WebSocket 服务 |
| `WS_LISTEN` | `websocket://0.0.0.0:8788` |
| `PUSH_API_LISTEN` | `http://127.0.0.1:3232`，可修改回环端口 |
| `PUSH_APP_KEY` | 默认为空，启用服务时设置为 URL 安全的随机应用标识 |
| `PUSH_APP_SECRET` | 默认为空，启用服务时设置为独立的随机密钥，仅服务端保存 |

`/v1/push/auth` 的限流不再提供独立环境变量：阈值取自 `config/identity.php` 的 `rate_limit.push_auth`（默认每个用户每 60 秒 30 次），调整直接改配置。
