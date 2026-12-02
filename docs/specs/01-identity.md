# 01 · Identity 模块设计：第三方登录、双 Token 会话与账号自助

> 状态：已实现（微信 / QQ 移动应用登录）。文中标注「待定」的条目是发布前必须补齐的契约，当前刻意未实现。
> 上游平台均未经真机验收，两个平台的生产开关默认关闭（见 7.3）。

## 1. 范围

**已实现**

- 第三方登录：微信（OAuth `code`）、QQ（SDK `access_token`），账号内身份只认 Fogport 的 `users.id`（UUIDv7）
- 显式注册：用户确认协议与隐私版本后，在同一事务内创建 用户 + 绑定 + 首个会话
- 双 Token 会话：Access Token（JWT，15 分钟）+ Refresh Token（随机 opaque，30 天固定上限，轮换）
- 账号自助：`GET/PATCH /me`、绑定列表、绑定新平台（需重新验证）、注销
- 被封禁账号的独立注销入口（凭已绑定平台身份发起并确认，不签发会话）
- 手机号登录、短信、验证码、密码全部移除；`users.phone_hash` 及其唯一索引由迁移删除

**明确不做 / 待定（发布契约）**

| 事项 | 现状与处理 |
| --- | --- |
| 解绑登录方式 | 没有解绑接口与流程。绑定只能随账号注销一起删除 |
| 跨注销的封禁标识保留 | **待定**。封禁账号可注销后用同一第三方身份重新注册（新 UUID），当前没有跨注销的封禁标记。上线前需确定「封禁身份黑名单」方案 |
| App Store 要求的等价登录 | **待定**。iOS 上架前接入通过 Apple 登录（Sign in with Apple），作为等价登录选项 |
| 大陆实名 | **待定**。未接入实名 SDK |
| `GET /users/{userId}` | 未开放。依赖 Safety 双向拉黑可用后再开放 |
| `avatar_key` 读写 | 未开放。`PATCH /me` 拒绝 `avatar_key`，出站也不输出；对象存储链路能验证归属后再开放 |
| 昵称 / 头像来源 | 不拉取第三方昵称头像。昵称默认「雾港用户」，默认头像由客户端内置 |
| 账号合并 | 不做。同一第三方身份只能属于一个账号：绑定到其他账号的身份返回 409；注册撞上同一身份时复用已建立的账号（见 4.1） |
| 注销时清理 Can / Chat 数据 | 未实现。这些模块尚无数据；有实际数据后在 `AccountService::destroyUser()` 的同一事务内追加 |
| QQ 重新验证的强度 | 见 4.4。服务端只能验证 `access_token` 有效，不能证明用户刚在平台重新授权 |

## 2. 数据模型

迁移（只新增，未改已合并迁移）：

| 版本 | 类 | 作用 |
| --- | --- | --- |
| `20261201010000` | `CreateUserSocialIdentities` | 新建 `user_social_identities` |
| `20261201010100` | `ModifyUsersAddRegistrationConsent` | `users` 新增协议 / 隐私版本与接受时间（先可空） |
| `20261201010200` | `ModifyUsersRemovePhoneHash` | 前置检查 → 协议列收紧为 NOT NULL → 删除 `phone_hash` 与 `uk_users_phone_hash` |

`user_social_identities`：

| 列 | 说明 |
| --- | --- |
| `id` | UUIDv7 |
| `user_id` | FK → `users.id`，`ON DELETE CASCADE`（注销时级联删除） |
| `provider` | `wechat` / `qq` |
| `app_id` | 服务端配置里登记的平台 AppID，不来自客户端 |
| `openid` | 平台返回的稳定用户标识；不是凭据，只用于定位账号 |
| `created_at` | 绑定时间 |

约束：`UNIQUE(provider, app_id, openid)`（一个平台身份只能属于一个账号）、`UNIQUE(user_id, provider)`（每个账号在单平台最多一个身份）。

`users` 新增：`terms_version`、`privacy_version`、`terms_accepted_at`，均 NOT NULL，记录注册时的协议确认。没有默认值：默认值会伪造从未发生过的「已同意」。

第三方 `access_token`、`refresh_token`、原始响应一律不落库。

### 2.1 存量库的升级前置条件

`20261201010200` 在动表之前检查：**每个已有用户都必须有至少一条绑定，且协议三列齐全**，否则抛出异常中止，不做任何变更（PostgreSQL 上 Phinx 以事务执行迁移）。空库直接通过。

存量库的操作顺序：执行前两条迁移 → 为每个用户回填绑定与协议记录 → 执行第三条迁移。若库内只有开发测试数据，确认后清空 `users` 即可。本次没有检查也没有操作任何生产库。

回滚（`down`）只能尽力而为：新用户没有手机号，`phone_hash` 以可空列 + 唯一索引恢复。

## 3. 站内双 Token

| | Access Token | Refresh Token |
| --- | --- | --- |
| 形态 | JWT，HS256（固定算法，`alg` 不符即拒） | 256 位随机数，base64url（43 字符） |
| 有效期 | 15 分钟（`JWT_ACCESS_TTL`，默认 900） | 会话创建时固定的 30 天上限（`JWT_REFRESH_TTL`），轮换**不顺延** |
| 存储 | 不入库 | 只存 SHA-256 到 `user_refresh_tokens.token_hash` |
| 关联 | `sub` = 用户 UUID，`sid` = `user_refresh_tokens.id` | `user_refresh_tokens.id` 即会话 ID |

Claims 只有 `iss / aud / sub / sid / iat / exp`。`firebase/php-jwt` 只校验签名与时间类 claim，其余由 `TokenService::parseAccessToken()` 核对：`exp` 必须是整数（没有有效期的声明即使签名合法也不能通过），`iss` / `aud` 必须匹配配置，`sub` / `sid` 必须是合法 UUID（伪造的字符串不会打到数据库）。

- **轮换**：`TokenService::refresh()` 全部在一个事务里完成，顺序固定：
  1. 按哈希定位候选会话（不加锁）；
  2. 锁 `users` 行并校验账号状态——被封禁直接拒绝，事务回滚，**不留下任何写入**（哈希不会被轮换）；
  3. 带条件的 `UPDATE` 完成轮换：只有哈希仍匹配、未吊销、未过期的行才会被改写，所以同一旧 Token 并发刷新只有一个成功，其余按 `TOKEN_REVOKED` 处理；旧 Token 立即失效。
- **每次受保护请求回表**：`AuthMiddleware` 调 `TokenService::authenticate()`，确认会话未吊销、未过期且账号未被封禁。因此退出、全端退出、封禁、注销之后，旧 Access Token 的下一次请求即失败。
- **登录态的存放**：`AuthMiddleware` 把 `[user_id, sid]` 写进请求对象的 `$context`（`support\Request::setIdentity()`）。Workerman 会把处理完的请求对象 `destroy()` 后缓存复用，而 `destroy()` 只清理 `context / properties / connection`，所以登录态不能放在声明属性上；中间件入口还会先 `clearIdentity()` 再解析。控制器统一用 `$request->requireIdentity()` / `identity()` 读取。
- **封禁**：阻止登录、刷新和一切受保护请求（403 `ACCOUNT_BANNED`）；禁言（`status = 2`）不影响登录。
- **密钥**：`JWT_ACCESS_SECRET` 为空或少于 32 字节时，`TokenService` 在装配阶段即抛异常，不会用弱密钥签发。中间件在第一次请求时才装配它：密钥缺失只会让鉴权接口返回 500（日志里有原因），不会让进程在路由加载阶段起不来。

锁顺序统一为 `users → user_refresh_tokens → user_social_identities`（登录、注册、刷新、绑定、注销都遵守），上游调用永远发生在数据库事务之外。

## 4. 一次性票据（Redis）

所有「先证明、后操作」的步骤都用 5 分钟、一次性的随机票据承载，键 `fogport:auth:ticket:{kind}:{nonce}`（nonce 为 256 位随机数，同时是键名的一部分），载荷只存 Redis。

消费是一段 Lua：读载荷 → 逐项核对期望字段 → 删除，三步原子完成；任何一项不符都会**立即删除票据**，不给二次尝试。格式校验在入口完成之后才消费票据，所以纯参数错误不会烧掉票据。

| kind | 签发时机 | 载荷 | 消费时核对 |
| --- | --- | --- | --- |
| `challenge` | `POST /auth/social/challenges` | `purpose`、`provider`；登录态用途另含 `user_id`、`sid` | 用途、平台、（登录态用途）用户与会话 |
| `register` | 登录命中未注册身份 | `provider`、`app_id`、`openid` | 仅 kind |
| `reauth` | `POST /auth/reauth/{provider}` 成功 | `user_id`、`sid`、`action`（`bind` / `delete`） | 用户、会话与动作：为绑定签发的票据不能用来注销，反之亦然 |
| `deletion` | `POST /auth/deletion/requests` 成功 | `user_id` | 仅 kind |

微信把 `challenge` 原样作为 OAuth `state` 传给 SDK，回调时客户端核对 `state` 未被篡改后再提交 `challenge + code`。QQ SDK 没有 state 机制，`challenge` 只用于绑定用途与时效。

### 4.1 登录 / 注册

1. `POST /auth/social/challenges {provider, purpose: "login"}` → `challenge`
2. `POST /auth/social/{provider}/login {challenge, code | access_token}`
   - 原子消费 challenge → 调平台接口换已验证身份 → 查绑定
   - 已绑定：锁用户行、校验状态、签发双 Token
   - 未绑定：返回 `registration_ticket`，**不签发任何 JWT**
3. `POST /auth/register {registration_ticket, terms_version, privacy_version}`
   - 版本必须与服务端配置完全一致，否则 400 `TERMS_VERSION_MISMATCH`（票据保留）
   - 消费票据 → 事务内创建 用户 + 绑定 + 会话 → **201**
   - 两张注册票据指向同一身份时（登录与注册之间另一端先完成了注册）：新建事务因唯一约束整体回滚，服务端确认冲突的确实是这个身份后，按登录流程校验已存在账号的状态并签发会话 → **200**，账号资料不被覆盖，也不会留下孤儿用户或孤儿会话。如果冲突的不是这个身份，原样抛出异常

### 4.2 绑定新平台

1. `POST /auth/reauth/{provider} {challenge, 凭据, action: "bind"}`（已绑定平台）→ `reauth_ticket`，凭据必须映射到本人**已有**的那条绑定
2. `POST /auth/social/challenges {provider, purpose: "bind"}` → 绑定当前用户与会话的 `challenge`
3. `POST /me/identities/{provider} {reauth_ticket, challenge, 凭据}`
   - 先消费 challenge 与声明为 `bind` 的 reauth 票据，再调平台接口
   - 上游往返期间会话可能已退出、账号可能刚被封禁，所以写绑定的事务里按 `users → session` 的顺序加锁后重新确认：账号未封禁、同一会话仍然有效，否则 403 / 401，不写入绑定
   - 锁住用户行后判断目标身份：
     - 与当前同一身份：幂等成功
     - 同一平台另一身份：409
     - 目标身份已绑定其他账号：409（唯一约束兜底）

### 4.3 注销

- 已登录：先 `POST /auth/reauth/{provider} {challenge, 凭据, action: "delete"}` 拿到声明为注销的 `reauth_ticket`，再 `DELETE /me {reauth_ticket}` → 204。为绑定签发的票据不能用于注销。`DELETE FROM users` 由外键级联在同一事务内清理分身、绑定、设备推送关联与全部会话。
- 被封禁（无法登录）：`POST /auth/social/challenges {purpose: "delete"}` → `POST /auth/deletion/requests {provider, challenge, 凭据}` → `deletion_ticket` → `POST /auth/deletion/confirm {deletion_ticket}` → 204。只对封禁账号发放，全程不签发会话。
- 注销后同一外部身份再次登录只会得到注册票据，必须显式重新注册并得到新的 UUID。

### 4.4 QQ 重新验证的强度

微信的 `code` 是用户本次授权产生、一次性、10 分钟有效的凭据，重新验证等价于「刚刚在平台完成了授权」。QQ 走 `access_token`：服务端调用官方 OpenID 接口只能证明 **token 当前有效**，不能证明用户刚刚在 QQ 侧重新授权。两者的差别必须在真机上评估后再决定 QQ 是否允许用于绑定 / 注销前的重新验证。

## 5. 上游调用

| 平台 | 接口（固定地址，不接受外部传入） | 入参 | 校验 |
| --- | --- | --- | --- |
| 微信 | `GET https://api.weixin.qq.com/sns/oauth2/access_token` | `appid`、`secret`、`code`、`grant_type=authorization_code` | `errcode` 40029 / 40163 → 凭据无效；其他 `errcode` → 上游不可用；取 `openid` |
| QQ | `GET https://graph.qq.com/oauth2.0/me` | `access_token`、`fmt=json` | 有 `error` → 凭据无效；**`client_id` 必须等于配置的 AppID**，否则拒绝；取 `openid` |

官方文档：

- 微信移动应用登录：<https://developers.weixin.qq.com/doc/oplatform/Mobile_App/WeChat_Login/Development_Guide.md>
- QQ 获取 OpenID：<https://wiki.connect.qq.com/获取用户openid_oauth2-0/>（文档以 PC 网站接入为例）

实现要点：

- 传输层用官方 `workerman/http-client`。HTTP Worker 保持 Event（libevent）事件循环，`app\process\Http::onMessage()` 把每个请求放进原生 Fiber 协程，等待上游时让出事件循环，其他请求不受影响；PDO / phpredis 的同步 I/O 行为不变
- 官方客户端默认 `verify_peer=false`、`allow_self_signed=true`，`WorkermanHttpTransport` 显式改为严格校验；不跟随重定向（微信的 query 带 `AppSecret`）
- 连接超时 3 秒、读超时 5 秒（可配）。超时后不重试，由客户端重新发起授权
- 日志只记状态码、错误类别与平台错误码，不记 URL、query、响应体与原始异常消息

## 6. 接口

前缀 `/v1`，响应统一 `{code, message, trace_id, data}`；204 时通过 `X-Trace-Id` 响应头回传 trace_id。`trace_id` 由全局 `TraceIdMiddleware` 生成或透传（`X-Trace-Id` 请求头，仅接受 `[0-9A-Za-z._-]{8,64}`）。无匹配路由返回同信封的 404（`10004`，不依赖框架的翻译组件）。

**请求体约定**：带请求体的接口只接受 `Content-Type: application/json`（或 `application/*+json`，可带 `charset` 等参数），内容必须是 JSON 对象，空对象 `{}` 合法。表单编码、缺失 Content-Type、非法 JSON、`null`、列表、标量一律 400 `INVALID_PARAM`。

| 方法与路径 | 鉴权 | 请求体 | 成功 |
| --- | --- | --- | --- |
| `POST /auth/social/challenges` | 匿名；`bind` / `reauth` 用途需登录态 | `{provider, purpose}` | 200：`{challenge, provider, purpose, expires_in: 300}` |
| `POST /auth/social/{provider}/login` | 匿名 | `{challenge, code}`（微信）或 `{challenge, access_token}`（QQ） | 200：`{access_token, token_type, expires_in, refresh_token, refresh_expires_at, user}` 或 `{registration_ticket, expires_in}` |
| `POST /auth/register` | 匿名 | `{registration_ticket, terms_version, privacy_version}` | 新建账号 **201**，复用并发注册已建立的账号 200；data 同登录（已注册） |
| `POST /auth/refresh` | 匿名 | `{refresh_token}` | 200：`{access_token, token_type, expires_in, refresh_token, refresh_expires_at}` |
| `POST /auth/logout` / `POST /auth/logout-all` | 登录态 | 无 | 200：`{}` |
| `POST /auth/reauth/{provider}` | 登录态 | `{challenge, code \| access_token, action}`，`action` 为 `bind` 或 `delete` | 200：`{reauth_ticket, expires_in: 300}` |
| `POST /auth/deletion/requests` | 匿名，仅封禁账号 | `{provider, challenge, code \| access_token}` | 200：`{deletion_ticket, expires_in: 300}` |
| `POST /auth/deletion/confirm` | 匿名 | `{deletion_ticket}` | 204 |
| `GET /me` / `PATCH /me` | 登录态 | `PATCH`：`{nickname?, bio?, gender?}` | 200：`{id, nickname, avatar_url, bio, gender, created_at}` |
| `GET /me/identities` | 登录态 | 无 | 200：`{identities: [{provider, linked_at}]}` |
| `POST /me/identities/{provider}` | 登录态 | `{reauth_ticket, challenge, code \| access_token}` | 200：同绑定列表 |
| `DELETE /me` | 登录态 | `{reauth_ticket}`（`action: delete` 签发） | 204 |

登录与注册响应中的 `user` 和 `GET /me`、`PATCH /me` 共用这六个资料字段（`ProfilePresenter`）。`avatar_url` 当前固定为 `null`，客户端显示内置默认头像。账号状态和协议确认记录仅保存在 `users` 表。

`avatar_key`、`trust_score`、`is_guardian` 与第三方身份标识（`openid` / `app_id`）均为内部字段。

`PATCH /me`：`nickname` 去首尾空白后 1–32 字；`bio` ≤ 255 字、可为 `null`（清空）；`gender` 只接受 JSON 整数 `0/1/2` 或 `null`（`true`、`"1"`、`1.0` 都被拒）。缺省字段保留原值，白名单之外的字段一律 400。

限流（`RateLimitMiddleware`，固定窗口，键 `fogport:rl:auth:{scene}:{key}`）：挑战与凭据交换类接口全部覆盖，按客户端 IP；登录态的敏感操作另按用户计。

| scene | 默认阈值 | 覆盖 |
| --- | --- | --- |
| `challenge` | 30 / 分钟 | `POST /auth/social/challenges` |
| `exchange` | 20 / 分钟 | 登录、注销申请与确认（IP）；reauth、绑定、`DELETE /me`（用户） |
| `register` | 10 / 分钟 | `POST /auth/register` |
| `refresh` | 60 / 分钟 | `POST /auth/refresh` |

**客户端 IP 的取法**：默认只用 TCP 连接的对端 IP。只有对端命中 `IDENTITY_TRUSTED_PROXIES`（IP 或 CIDR，逗号分隔）时，才采信它在 `X-Forwarded-For` 末尾写入的那一个地址，且必须是合法 IP，否则退回对端 IP。不使用 Webman 的 `getRealIp()`——它信任一切内网对端的转发头，而面向内网的直连客户端并不都是可信代理。

反向代理的正确配置：

- 应用直接暴露给客户端：`IDENTITY_TRUSTED_PROXIES` 留空，每个客户端按自己的地址计数
- 应用在 nginx 等反向代理之后：把代理地址（或网段）填入 `IDENTITY_TRUSTED_PROXIES`，并让直接面对应用的这一跳把真实客户端 IP 写到 `X-Forwarded-For` 的**最后一个**值（追加模式 `proxy_add_x_forwarded_for` 满足这一点；多级代理时要保证最后一跳看到的是真实客户端）。配置错误时所有客户端会共用代理的那一个计数

### 6.1 错误码（Identity 2xxxx）

| 码 | HTTP | 含义 |
| --- | --- | --- |
| `10001 INVALID_PARAM` | 400 | 参数缺失 / 格式错误 / 越权字段 / 请求体不是严格的 JSON 对象 / `action` 不合法 |
| `10002 UNAUTHORIZED` | 401 | 未登录、签名错误、`alg` / `iss` / `aud` 不符、缺少整数 `exp`、`sub` / `sid` 不是 UUID |
| `10003 FORBIDDEN` | 403 | 重新验证凭据与本人绑定不一致；非封禁账号走封禁注销入口 |
| `10004 NOT_FOUND` | 404 | 无匹配路由 |
| `10005 RATE_LIMITED` | 429 | 限流 |
| `20003 TOKEN_EXPIRED` | 401 | Access Token 过期 |
| `20004 TOKEN_REVOKED` | 401 | 会话已吊销 / 过期 / 不存在，Refresh Token 无效或已被使用；等待上游期间会话失效的绑定 |
| `20005 ACCOUNT_BANNED` | 403 | 账号被封禁 |
| `20008 SOCIAL_CHALLENGE_INVALID` | 400 | 挑战不存在、过期、已被使用或与用途 / 平台 / 会话不符 |
| `20009 SOCIAL_TICKET_INVALID` | 400 | 注册 / 重新验证 / 注销票据无效或已被使用 |
| `20010 SOCIAL_PROVIDER_UNAVAILABLE` | 404 / 503 | 平台未配置或开关关闭 |
| `20011 SOCIAL_UPSTREAM_ERROR` | 502 | 平台接口不可用、超时、TLS 校验失败、响应异常 |
| `20012 SOCIAL_IDENTITY_CONFLICT` | 409 | 同一平台绑定另一身份，或目标身份已绑定其他账号 |
| `20013 TERMS_VERSION_MISMATCH` | 400 | 协议 / 隐私版本与服务端不一致 |
| `20014 SOCIAL_CREDENTIAL_REJECTED` | 400 | 平台拒绝了 `code` / `access_token`（含 QQ `client_id` 不符） |

`20001 / 20002` 原为短信错误码，已废弃且不再复用。

## 7. 配置

### 7.1 `config/identity.php` 读取的环境变量

| 变量 | 说明 |
| --- | --- |
| `JWT_ACCESS_SECRET` | HS256 密钥，≥ 32 字节 |
| `JWT_ACCESS_TTL` / `JWT_REFRESH_TTL` | Access 有效期 / 会话固定上限（秒） |
| `IDENTITY_JWT_ISSUER` / `IDENTITY_JWT_AUDIENCE` | JWT `iss` / `aud` |
| `IDENTITY_TERMS_VERSION` / `IDENTITY_PRIVACY_VERSION` | 当前协议 / 隐私版本；客户端注册时必须回传一致 |
| `IDENTITY_WECHAT_ENABLED` + `WECHAT_APP_ID` + `WECHAT_APP_SECRET` | 微信开放平台「移动应用」 |
| `IDENTITY_QQ_ENABLED` + `QQ_APP_ID` | QQ 互联「移动应用」 |
| `IDENTITY_SOCIAL_CONNECT_TIMEOUT` / `IDENTITY_SOCIAL_TIMEOUT` | 上游连接 / 读超时（秒） |
| `IDENTITY_RL_*_LIMIT` | 各场景限流阈值 |
| `IDENTITY_TRUSTED_PROXIES` | 受信代理列表（IP 或 CIDR，逗号分隔）；留空表示只按 TCP 对端 IP 限流 |

`config/app.php` 另外读取 `APP_DEBUG`（见 7.2）。示例见 `.env.example`：密钥类变量都是空值加说明，不提供任何可直接使用的占位密钥。

### 7.2 部署约束

- **`.env` 覆盖进程环境变量**：webman 的每个 Worker 启动时用 `Dotenv::createUnsafeMutable` 重新加载项目 `.env`，`.env` 里的值会覆盖容器 / 进程注入的同名变量。配置必须落在 `.env`，或确保部署环境没有 `.env` 文件
- **`APP_DEBUG` 必须为 false**：`config/app.php` 的 `debug` 由 `APP_DEBUG` 解析，未设置或无法识别一律按 false。只有显式 `true` / `1` 时未预期异常的原始消息才会进入响应；生产兜底错误固定为「服务器内部错误，请稍后重试」并带 `trace_id`，完整堆栈只进日志
- **`JWT_ACCESS_SECRET`**：留空或少于 32 字节时鉴权接口返回 500（日志里有原因），其余接口不受影响；轮换会使所有 Access Token 立即失效（Refresh Token 不受影响）
- **反向代理**：按 6 节的说明配置 `IDENTITY_TRUSTED_PROXIES` 与 `X-Forwarded-For`，否则所有客户端共用代理的一个限流计数
- 出站必须能访问 `api.weixin.qq.com:443` 与 `graph.qq.com:443`，TLS 证书链需被系统信任（未配置 `cafile` 时走系统默认信任库）
- 队列消费者等非 HTTP 进程不走 Fiber 包裹，不要在这些进程里直接调用上游网关

### 7.3 第三方平台接入与验收

**微信**

1. 微信开放平台注册开发者账号，创建并审核通过**移动应用**，申请「微信登录」能力并通过审核
2. 填写 `WECHAT_APP_ID`、`WECHAT_APP_SECRET`；未上架应用有每日登录次数限制（接口错误码 10060）
3. 客户端：把 `challenge` 作为 `SendAuthReq.state`（不超过 1KB，仅含 base64url 字符集）；回调时核对 `state` 与本地一致，再提交 `challenge + code`

**QQ**

1. QQ 互联创建**移动应用**并审核通过，填写 `QQ_APP_ID`（OpenID 接口只需 `access_token`，服务端不需要 AppKey）
2. 服务端 OpenID 接口文档以 PC 网站接入为例，移动应用必须真机验证 `access_token` 在该接口上的可用性

**真机验收清单（两个平台各自）**

- [ ] iOS / Android 各一台真机完成：登录 → 注册 → 退出 → 再登录
- [ ] 用户取消授权、平台返回无效凭据时，客户端收到 `20014` 并能重新发起
- [ ] 同一账号在第二台设备绑定另一平台，再分别用两个平台登录到同一 UUID
- [ ] 同一第三方身份在第二个账号上绑定，收到 `20012`
- [ ] 断网 / 弱网下上游超时，客户端在约 5–7 秒内收到 `20011`，重新发起授权可恢复
- [ ] （QQ）评估 SDK 返回的 `access_token` 是否会被复用，据 4.4 决定是否允许 QQ 用于重新验证
- [ ] 验收通过后再把对应 `IDENTITY_*_ENABLED` 置为 `true`

**停止使用某个平台**：把它的 `IDENTITY_*_ENABLED` 置为 `false`。挑战接口立即返回 404，已绑定数据保留，用户仍可用其他已绑定平台登录。若用户只有这一个平台绑定，则无法登录，需要先提供替代路径再关闭。

## 8. 测试

- 单元测试（不联网）：`tests/Unit/Identity/` 覆盖固定地址与参数、响应解析、错误码映射、QQ `client_id` 核对、开关与配置失败、TLS 选项、日志不含凭据（`SocialProviderTest`）；客户端 IP 的取法与受信代理（`ClientIpTest`）；`APP_DEBUG` 解析与兜底错误不泄漏、无匹配路由的 404 信封（`ErrorMaskingTest`）
- 集成测试（真实 PostgreSQL + Redis，上游为桩）：`tests/Feature/Identity/` 覆盖迁移（空库 / 回滚 / 存量阻断 / 回填后通过）、登录注册重放、注册冲突复用、会话刷新（封禁零写入、严格 JWT 声明）与失效、票据用途与会话绑定、等待上游期间会话失效 / 封禁、绑定冲突、注销与重注册、封禁注销入口、限流，以及多进程并发（同一旧 Refresh Token、同一身份并发注册、同一挑战并发消费）
- 真实路由边界（`HttpBoundaryTest`）：`tests/Support/HttpKernel.php` 在进程内加载真实的 config / 路由，用 `app\process\Http::onMessage` 分发（路由 → 中间件 → 控制器 → 异常处理），并照搬 `TcpConnection::baseRead` 的请求模板缓存。覆盖严格的 JSON 请求体、注册 201 / 200 与 `linked_at`、撤销会话后相同报文不能拿到 bind / reauth 挑战、reauth 必须带 `action`、限流按对端 IP 与受信代理、`APP_DEBUG=false` 时兜底错误不带底层信息
- 集成测试只认 `IDENTITY_TEST_DB_*` 与 `IDENTITY_TEST_REDIS_*` 环境变量，库名必须包含 `test`；未配置时整类跳过，不会连接默认开发 / 生产库

```bash
# 在隔离的测试库 / 测试 Redis 上运行（容器内执行，镜像自带 PHP 8.3 与所需扩展）
docker run --rm --network <测试网络> \
  -e IDENTITY_TEST_DB_HOST=<pg> -e IDENTITY_TEST_DB_PORT=5432 -e IDENTITY_TEST_DB_DATABASE=fogport_test \
  -e IDENTITY_TEST_DB_USERNAME=<user> -e IDENTITY_TEST_DB_PASSWORD=<pass> \
  -e IDENTITY_TEST_REDIS_HOST=<redis> -e IDENTITY_TEST_REDIS_PORT=6379 \
  -v "$PWD:/app" -w /app fogport-php:8.3 vendor/bin/phpunit
```

测试会 `TRUNCATE users CASCADE` 并在迁移用例里重建整个 `public` schema，只能指向一次性库。
