# 01 · Identity 模块设计：第三方登录、会话、分身与身份安全

> 状态：已实现微信 / QQ 移动应用登录及第一阶段身份安全基础。文中标注「待定」的条目保留为发布契约。
> 上游平台均未经真机验收，两个平台的生产开关默认关闭（见 7.3）。

## 1. 范围

**已实现**

- 第三方登录：微信（OAuth `code`）、QQ（SDK `access_token`），账号内身份只认 Fogport 的 `users.id`（UUIDv7）
- 显式注册：用户确认协议与隐私版本后，在同一事务内创建 用户 + 绑定 + 首个会话
- 双 Token 会话：Access Token（JWT，15 分钟）+ Refresh Token（随机 opaque，30 天固定上限，轮换）
- 账号自助：`GET/PATCH /me`、绑定列表、绑定新平台（需重新验证）、注销
- 被封禁账号的独立注销入口（凭已绑定平台身份发起并确认，不签发会话）
- 跨注销封禁标记、分身卡管理、推送设备上报、公开作者渲染与跨模块 IdentityFacade
- 公开真身主页 `GET /users/{userId}`：需登录态；非法 UUID、双向拉黑（经 Safety）、账号不存在或已封禁统一返回 404，防枚举
- 手机号登录、短信、验证码、密码全部移除；`users.phone_hash` 及其唯一索引由迁移删除

**明确不做 / 待定（发布契约）**

| 事项 | 现状与处理 |
| --- | --- |
| 解绑登录方式 | 没有解绑接口与流程。绑定只能随账号注销一起删除 |
| App Store 要求的等价登录 | **待定**。iOS 上架前接入通过 Apple 登录（Sign in with Apple），作为等价登录选项 |
| 大陆实名 | **待定**。未接入实名 SDK |
| `avatar_key` 读写 | 未开放。`PATCH /me` 拒绝 `avatar_key`，出站也不输出；对象存储链路能验证归属后再开放 |
| 昵称 / 头像来源 | 不拉取第三方昵称头像。昵称默认「雾港用户」，默认头像由客户端内置 |
| 账号合并 | 不做。同一第三方身份只能属于一个账号：绑定到其他账号的身份返回 409；注册撞上同一身份时复用已建立的账号（见 4.1） |
| 注销时清理 Can / Chat 数据 | **待决，未实施**。Can / Chat / 点赞 / 举报等记录当前全部保留（见 4.3 注销保留矩阵）；未获产品决定前不实施任何跨模块批量删除或级联 |
| QQ 重新验证的强度 | 见 4.4。服务端只能验证 `access_token` 有效，不能证明用户刚在平台重新授权 |

## 2. 数据模型

迁移（只新增，未改已合并迁移）：

| 版本 | 类 | 作用 |
| --- | --- | --- |
| `20261201010000` | `CreateUserSocialIdentities` | 新建 `user_social_identities` |
| `20261201010100` | `ModifyUsersAddRegistrationConsent` | `users` 新增协议 / 隐私版本与接受时间（先可空） |
| `20261201010200` | `ModifyUsersRemovePhoneHash` | 前置检查 → 协议列收紧为 NOT NULL → 删除 `phone_hash` 与 `uk_users_phone_hash` |
| `20261202010000` | `CreateBannedIdentityMarkers` | 新建跨注销的 `banned_identity_markers` |
| `20261202020000` | `AddCleanupIndexesToUserRefreshTokens` | 为失效会话清理增加索引 |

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

### 2.2 跨注销封禁标记与标识职责

- `users.id` 是账户 UUID，`(provider, app_id, openid)` 只在 Identity 内定位社交绑定。封禁标记仅保存 `identity_type`、`HMAC-SHA256(ban_marker_secret, "provider:app_id:openid")` 的 64 位十六进制结果、来源账户 UUID、原因与时间。来源账户 UUID 可用于申诉及审计，无用户外键，注销后标记继续有效。
- `(identity_type, identity_hash)` 对 `lifted_at IS NULL` 部分唯一。标记生效要求未解封且 `expires_at > NOW()` 或无截止时间。重复登记保留永久封禁或最晚截止时间，解封写入 `lifted_at`。当前只登记已绑定的社交身份。
- `IdentityFacade::banUser()` 在同一事务内封禁账号、吊销全部会话、登记全部绑定。账号状态没有自动过期字段，标记过期只影响标记拦截；`unbanUser()` 恢复仍存在的账号并按原 UUID 解封标记，已吊销会话需要重新登录。被封禁账号注销时，保留生效标记的原因、期限和来源账户。当前绑定缺少生效标记时，补写永久标记。
- `persona_id` 用于本人管理和内部资料查询。帖子公开分身只出站 `mode`、`scoped_token`、`display_name`、`avatar_code`、`mood_tag`、`is_op`。`HmacSigner::scopedToken()` 使用独立的 `SCOPED_TOKEN_SECRET` 对 `can_id:user_id` 签名并截取 16 位十六进制，同帖稳定，跨帖不同。会话未亮真身时只出站 `mode`、`display_name`、`avatar_code`、`mood_tag`。
- 其他模块通过容器中的 `IdentityFacadeInterface` 获取 Identity 能力。`assertAuthorAllowed(userId, mode, personaId)` 先校验账号存在且未被封禁，再在分身模式下校验分身存在、属于该账号且未软删除。
- `renderAuthorsBatch()` 保留输入键和顺序。真身项接收 `{mode: "REAL", user_id, show_guardian?}`，分身项接收 `{mode: "PERSONA", persona_id, scoped_token, is_op?}`。合法 UUID 按模式分别批量查 `users` 和 `personas`，每张表最多一次查询。分身资料修改即时生效，软删除的分身继续用于历史展示。缺失或无效的分身标识显示「已注销用户」，`avatar_code` 和 `mood_tag` 为 `null`。已注销的真身作者或已亮真身的会话对端也显示「已注销用户」，`user_id` 和 `avatar_url` 为 `null`。作者与会话对端经 `AuthorPresenter` 白名单渲染，推送凭据供内部 `getPushDevices()` 使用。

## 3. 站内双 Token

| | Access Token | Refresh Token |
| --- | --- | --- |
| 形态 | JWT，HS256（固定算法，`alg` 不符即拒） | 256 位随机数，base64url（43 字符） |
| 有效期 | 15 分钟（固定 900 秒） | 会话创建时固定的 30 天上限，轮换**不顺延** |
| 存储 | 不入库 | 只存 SHA-256 到 `user_refresh_tokens.token_hash` |
| 关联 | `sub` = 用户 UUID，`sid` = `user_refresh_tokens.id` | `user_refresh_tokens.id` 即会话 ID |

Claims 只有 `iss / aud / sub / sid / iat / exp`。`firebase/php-jwt` 只校验签名与时间类 claim，其余由 `TokenService::parseAccessToken()` 核对：`exp` 必须是整数（没有有效期的声明即使签名合法也不能通过），`iss` / `aud` 必须匹配配置，`sub` / `sid` 必须是合法 UUID（伪造的字符串不会打到数据库）。

- **轮换**：`TokenService::refresh()` 全部在一个事务里完成，顺序固定：
  1. 按哈希定位候选会话（不加锁）；
  2. 锁 `users` 行并校验账号状态——被封禁直接拒绝，事务回滚，**不留下任何写入**（哈希不会被轮换）；
  3. 带条件的 `UPDATE` 完成轮换：只有哈希仍匹配、未吊销、未过期的行才会被改写，所以同一旧 Token 并发刷新只有一个成功，其余按 `TOKEN_REVOKED` 处理；旧 Token 立即失效。
- **每次受保护请求回表**：`AuthMiddleware` 调 `TokenService::authenticate()`，确认会话未吊销、未过期且账号未被封禁。因此退出、全端退出、封禁、注销之后，旧 Access Token 的下一次请求即失败。
- **登录态的存放**：`AuthMiddleware` 把 `[user_id, sid]` 写进请求对象的 `$context`（`support\Request::setIdentity()`）。Workerman 会把处理完的请求对象 `destroy()` 后缓存复用，而 `destroy()` 只清理 `context / properties / connection`，所以登录态不能放在声明属性上；中间件入口还会先 `clearIdentity()` 再解析。控制器统一用 `$request->requireIdentity()` / `identity()` 读取。
- **封禁**：登录、刷新及受保护请求均被拦截。检查到封禁状态返回 403 `ACCOUNT_BANNED`；已吊销的会话可在回表时先返回 401 `TOKEN_REVOKED`。禁言（`status = 2`）不影响登录。
- **密钥**：`JWT_ACCESS_SECRET` 为空或少于 32 字节时，`TokenService` 在装配阶段即抛异常，不会用弱密钥签发。中间件在第一次请求时才装配它：密钥缺失只会让鉴权接口返回 500（日志里有原因），不会让进程在路由加载阶段起不来。

会话、账号、绑定和分身的写入遵循[全局行锁顺序](00-conventions.md#postgresql-行锁顺序)。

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
   - 未绑定：检查生效的封禁标记。命中返回 403 `ACCOUNT_BANNED`；通过后才返回 `registration_ticket`，不签发 JWT
3. `POST /auth/register {registration_ticket, terms_version, privacy_version}`
   - 版本必须与服务端配置完全一致，否则 400 `TERMS_VERSION_MISMATCH`（票据保留）
   - 消费票据 → 事务内复核封禁标记，创建用户、会话与绑定 → **201**。绑定写入后、提交前再次查询，覆盖写入等待原账号注销的并发窗口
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
     - 新绑定命中生效封禁标记：403 `ACCOUNT_BANNED`（写入前检查，提交前复核）
     - 目标身份已绑定其他账号：409（唯一约束兜底）

### 4.3 注销

**入口与复核**

- 已登录：先 `POST /auth/reauth/{provider} {challenge, 凭据, action: "delete"}` 拿到声明为注销的 `reauth_ticket`，再 `DELETE /me {reauth_ticket}` → 204。为绑定签发的票据不能用于注销。票据先于删除事务消费；删除事务在 `users` 行锁后按与绑定相同的复核顺序复核**账号资格与会话仍有效**（`assertNotBanned` → `lockActiveSession`）——票据消费与拿锁之间会话被退出 / 全端吊销时按现有 401 `TOKEN_REVOKED` 语义拒绝，账号 / 会话 / 绑定不被删除、不发注销事件；账号刚被封禁时按 403 `ACCOUNT_BANNED` 拒绝（此后走封禁注销入口）。`DELETE FROM users` 由外键级联在同一事务内清理分身、绑定、设备推送关联与全部会话。事务提交后发布 `identity.user_deleted`（`{user_id}`），Safety 监听清理双向拉黑关系。
- 被封禁（无法登录）：`POST /auth/social/challenges {purpose: "delete"}` → `POST /auth/deletion/requests {provider, challenge, 凭据}` → `deletion_ticket` → `POST /auth/deletion/confirm {deletion_ticket}` → 204。只对封禁账号发放，全程不签发会话，**删除事务内不做会话复核**（没有会话）。解封后已签发的注销票据是否继续有效是待决产品项；在此之前票据本身不校验账号状态。
- 正常账号注销后，同一外部身份可领取注册票据并显式注册取得新 UUID。封禁账号注销时先保留现有生效标记并补齐缺失或已过期的标记，再级联删除账号数据。生效标记会阻止领取注册票据、提交旧票据和绑定到其他账号。

**注销保留矩阵（当前行为，跨模块数据保留是现行契约）**

Identity 级联删除的只有 `users` 及其同库外键（分身、绑定、推送设备、会话）。Can / Chat / Safety 的表对 `users` 零外键，**注销不删除任何内容记录**；作者身份经 `AuthorPresenter` 兜底渲染为「已注销用户」（真身 `user_id` 出站为 `null`，分身资料取软删/缺失兜底，`avatar_code` / `mood_tag` 为 `null`）。

| 记录 | 保留 | 展示 / 计数 | 后续交互（当前行为） |
| --- | --- | --- | --- |
| 罐头 `cans` | 保留 | 列表 / 详情 / 捞罐池继续可见，作者显示「已注销用户」 | 拉黑关系清理后仍可被他人捞取、评论、点赞 |
| 评论 `comments` | 保留（participants 行保留） | 正常 / 折叠状态不变，作者显示「已注销用户」 | 可继续被引用（同罐 scoped_token 不变）与回复 |
| 点赞 `can_likes` | 保留 | `like_count` 不变 | 已注销用户不可能再产生新点赞（会话已删） |
| 私聊 `conversations` / `messages` | 保留 | 拉黑清理后，**存续成员**可直接查看：会话重新出现在存续成员列表、历史消息可读，对端显示「已注销用户」（出站占位） | 三条路径各自独立：① 存续成员凭登录鉴权与成员资格直接读列表 / 历史（无须先走 `fromContent`，也无须对端活跃，仅按当前拉黑关系过滤）；② `fromContent` 新建与复用同口径复核来源可见性与对端活跃 → **404**；③ 发送 / 亮相一律校验对端活跃 → **404**（历史保留） |
| 捞罐池投影 | 保留 | ZSET 分值随打分公式自然衰减，由定时修剪收敛 | 罐头若被硬删，`projectById` 无法得到 `sea_id`，必须单独 ZREM（见待决矩阵） |
| 举报 `reports` | 保留 | 举报与处置记录按举报留存契约归档 | 不因注销回滚 |
| 双向拉黑 `user_blocks` | **删除**（`identity.user_deleted` 提交后 Safety 清理） | 不再展示 | 拉黑隔离随之消失——这是「历史聊天可重现」的根因，见下 |

**待决矩阵（未获产品决定前不实施；不作为默认行为）**

| 待决项 | 影响与建议方向 |
| --- | --- |
| 公开罐头是否继续入池与可交互 | 若选择下架：注销时或展示时过滤作者已删除的罐头；入池移除需要按 `sea_id` 逐条 ZREM（硬删路径拿不到 `sea_id`，需注销时先查再删或维护投影） |
| 评论引用与折叠历史 | 若选择隐藏评论：列表出站过滤 `author_user_id` 已删除的行会改变分页游标语义，建议展示层过滤而非删除 |
| 点赞计数 | 若选择清零：跨模块事务（Can 表 + 计数列），需锁父罐行；建议保留计数（当前行为） |
| Chat 历史 | 若选择强一致清理：删除会话 / 消息要覆盖存量、锁顺序（用户对咨询锁 → 会话行）与并发新写入（发送中的会话行锁、提交后投影）。`fromContent`（新建与复用）及发送 / 亮相已有对端活跃校验（404）；存续成员的列表 / 历史直读是可见性设计本身 |
| 举报归档与删除时间点 | 建议保留全部举报记录至法定期限（现行），删除动作与举报审计解耦 |
| 封禁票据解封后是否有效 | 若决定「解封即作废未用票据」：票据消费时回查账号状态即可；当前按票据自身 TTL（300s）处理 |

若未来把强一致清理纳入注销事务，必须同步验证：存量数据规模与分批、锁顺序（`users` → 用户对咨询锁 → 各模块行）、注销与并发写入的交错（复用现有公开边界与用户对锁协议），以及 Redis 投影（池 / seen / 会话水位）的提交后一致性——不需要工作流引擎。

### 4.4 重新验证策略与 QQ 凭据强度

重新验证在两个平台默认开放：配置不再提供平台级开关，`AuthService` 读取不到 `allow_reauth` 时按开放处理；确需收紧时在服务装配层注入关闭策略（该平台的重验交换返回 403 `FORBIDDEN`）。平台验证返回后，服务端按统一锁顺序复核用户状态、发起会话和本人原绑定，全部有效并提交 PostgreSQL 事务后，再向 Redis 写入并返回重验票据。

微信的 `code` 是用户本次授权产生、一次性、10 分钟有效的凭据，重新验证等价于「刚刚在平台完成了授权」。QQ 走 `access_token`：服务端调用官方 OpenID 接口只能证明 **token 当前有效**，不能证明用户刚刚在 QQ 侧重新授权。上线前在真机评估 QQ SDK 凭据复用情况，若凭据可被复用，先注入关闭策略再开放 QQ 重验。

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
- 连接超时 3 秒、读超时 5 秒。超时后不重试，由客户端重新发起授权
- 日志只记状态码、错误类别与平台错误码，不记 URL、query、响应体与原始异常消息

## 6. 接口

接口前缀为 `/v1`，采用总纲的[统一响应格式](../../PROJECT_SPEC.md#71-统一响应格式)及[通用 JSON 入参约定](00-conventions.md#http-json-入参)。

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
| `GET /users/{userId}` | 登录态 | 无 | 200：`{id, nickname, avatar_url, bio, gender, created_at}`。非法 UUID、双向拉黑、账号不存在或已封禁统一 404，不区分原因（防枚举） |
| `GET /personas` | 登录态 | 无 | 200，`{personas: [...]}`（本人有效常驻分身，按创建时间升序） |
| `POST /personas` | 登录态 | `{alias_name, avatar_code?, mood_tag?, is_ephemeral?}` | 201，分身管理视图 |
| `PATCH /personas/{personaId}` | 登录态 | `{alias_name?, avatar_code?, mood_tag?}` | 200，分身管理视图 |
| `DELETE /personas/{personaId}` | 登录态 | 无 | 204，标记 `is_deleted = true` |
| `PUT /devices/push-token` | 登录态 | `{platform, vendor, push_token, device_id}` | 200，`{platform, vendor, device_id}` |

登录与注册响应中的 `user` 和 `GET /me`、`PATCH /me` 共用这六个资料字段（`ProfilePresenter`）。`avatar_url` 当前固定为 `null`，客户端显示内置默认头像。账号状态和协议确认记录仅保存在 `users` 表。

`avatar_key`、`trust_score` 与第三方身份标识（`openid` / `app_id`）均为内部字段。守护者标识由真身作者展示的 `show_guardian` 控制。

`PATCH /me`：`nickname` 去首尾空白后 1–32 字；`bio` ≤ 255 字、可为 `null`（清空）；`gender` 只接受 JSON 整数 `0/1/2` 或 `null`（`true`、`"1"`、`1.0` 都被拒）。缺省字段保留原值，白名单之外的字段一律 400。

**分身卡**管理视图含 `id, alias_name, avatar_code, mood_tag, is_ephemeral, created_at`。昵称去除首尾空白后为 1–32 字符且需包含可见内容，头像编码和情绪标签可为 `null`，字符串去除首尾空白后须为 1–32 字符。一次性分身以 JSON 布尔值 `is_ephemeral: true` 创建，不计入默认 5 个常驻上限，也不会出现在常驻列表。管理分身或校验发言资格时，访问已删除或他人的分身，以及提交无效 UUID，均返回 404 `PERSONA_NOT_FOUND`。软删除保留分身行供历史展示，账号注销级联删除分身行后，历史内容显示「已注销用户」。

**推送设备**按 `(device_id, vendor)` 原子上报，同时绑定当前登录账号与认证会话 `session_id`（同模块可空外键指向 `user_refresh_tokens.id`，`ON DELETE CASCADE`）；事务内按 `users → user_refresh_tokens → user_push_devices` 锁顺序复核账号活跃与会话有效。切换登录账号后更新同一条记录的 `user_id`、`session_id`、平台、Token 和更新时间。iOS 允许 `apns/fcm`，Android 允许 `fcm/huawei/xiaomi/oppo/vivo/honor`。`push_token`、`device_id` 分别最多 512、128 字符。上报响应只回传设备、平台与厂商。读取可投递设备列表只返回账号活跃且所绑会话仍属于该用户、未吊销、未过期的记录；存量 `session_id IS NULL` 的记录兼容保留且在客户端通过有效会话重新上报前不参与投递；单端退出删除该会话绑定的设备行，全端退出 / 封禁 / 账号注销移除该用户全部绑定；自然过期会话经定时清理删除时，经外键 `ON DELETE CASCADE` 自动清理对应设备绑定与 `push_token`，不再长期滞留表内。

限流（`RateLimitMiddleware`，精确滑动窗口，键 `fogport:rl:sliding:auth:{scene}:{key}`）：挑战与凭据交换类接口全部覆盖，按客户端 IP；登录态的敏感操作另按用户计。

| scene | 默认阈值 | 覆盖 |
| --- | --- | --- |
| `challenge` | 30 / 分钟 | `POST /auth/social/challenges` |
| `exchange` | 20 / 分钟 | 登录、注销申请与确认（IP）；reauth、绑定、`DELETE /me`（用户） |
| `register` | 10 / 分钟 | `POST /auth/register` |
| `refresh` | 60 / 分钟 | `POST /auth/refresh` |

**客户端 IP 的取法**：默认只用 TCP 连接的对端 IP。只有对端命中 `IDENTITY_TRUSTED_PROXIES`（IP 或 CIDR，逗号分隔）时，才采信它在 `X-Forwarded-For` 末尾写入的那一个地址，且必须是合法 IP，否则退回对端 IP。不使用 Webman 的 `getRealIp()`——它信任一切内网对端的转发头，而面向内网的直连客户端并不都是可信代理；应用侧也不解析未经接入的自定义 CDN 请求头。

反向代理与 CDN 的部署口径：

- 应用直接暴露给客户端：`IDENTITY_TRUSTED_PROXIES` 留空，每个客户端按自己的地址计数
- 应用在 nginx 等反向代理之后（含 CDN → 反向代理多跳链路）：把直接面向应用的反代地址（或网段）填入 `IDENTITY_TRUSTED_PROXIES`，并由反代层按实际接入的 CDN 受信网段与来源头校验真实客户端 IP 后，把经核实的单个真实客户端 IP 写到 `X-Forwarded-For` 的**最后一个**值（如 `proxy_add_x_forwarded_for`；未经反代信任校验的前序值或伪造转发头会被忽略）。配置错误时所有客户端会共用代理的那一个计数

### 6.1 错误码（Identity 2xxxx）

| 码 | HTTP | 含义 |
| --- | --- | --- |
| `10001 INVALID_PARAM` | 400 | 参数缺失 / 格式错误 / 越权字段 / 请求体不是严格的 JSON 对象 / `action` 不合法 |
| `10002 UNAUTHORIZED` | 401 | 未登录、签名错误、`alg` / `iss` / `aud` 不符、缺少整数 `exp`、`sub` / `sid` 不是 UUID |
| `10003 FORBIDDEN` | 403 | 重新验证凭据与本人绑定不一致；非封禁账号走封禁注销入口 |
| `10004 NOT_FOUND` | 404 | 无匹配路由 |
| `10005 RATE_LIMITED` | 429 | 限流 |
| `20003 TOKEN_EXPIRED` | 401 | Access Token 过期 |
| `20004 TOKEN_REVOKED` | 401 | 会话已吊销 / 过期 / 不存在，Refresh Token 无效或已被使用；等待上游期间会话失效的绑定或重验 |
| `20005 ACCOUNT_BANNED` | 403 | 账号被封禁或命中生效身份封禁标记 |
| `20006 PERSONA_NOT_FOUND` | 404 | 分身不存在、已删除或不属于本人 |
| `20007 PERSONA_LIMIT_EXCEEDED` | 400 | 常驻分身数量达到上限 |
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

只有 8 个环境变量走 `.env`（密钥 / 凭据与部署环境差异），其余（协议版本、分身上限、票据与 Token TTL、限流阈值、上游超时、会话清理参数）都是 `config/identity.php` 及 `TokenService::pruneStaleSessions()` 内的固定值，调整直接改代码。

| 变量 | 说明 |
| --- | --- |
| `JWT_ACCESS_SECRET` | HS256 密钥，≥ 32 字节 |
| `IDENTITY_BAN_MARKER_SECRET` | 封禁标记专用 HMAC 密钥，≥ 32 字节；部署前配置并长期稳定保管 |
| `IDENTITY_TRUSTED_PROXIES` | 受信代理列表（IP 或 CIDR，逗号分隔）；留空表示只按 TCP 对端 IP 限流 |
| `IDENTITY_WECHAT_ENABLED` + `WECHAT_APP_ID` + `WECHAT_APP_SECRET` | 微信开放平台「移动应用」 |
| `IDENTITY_QQ_ENABLED` + `QQ_APP_ID` | QQ 互联「移动应用」 |

会话清理不需要环境变量：每天 04:15 由 Crontab 进程执行，批量 1000、吊销会话保留 7 天、过期会话保留 1 天、单次最多 50 批（`TokenService` 内置，测试可经可选参数覆盖小批量；单机 Crontab 直调，无分布式锁，同库单活调度）。`allow_reauth` 平台开关已随本次精简移除，读取不到时按开放处理（见 4.4）。

`config/app.php` 另外读取 `APP_DEBUG`（见 7.2）。示例见 `.env.example`：密钥类变量都是空值加说明，不提供任何可直接使用的占位密钥。

### 7.2 部署约束

- **`.env` 覆盖进程环境变量**：webman 的每个 Worker 启动时用 `Dotenv::createUnsafeMutable` 重新加载项目 `.env`，`.env` 里的值会覆盖容器 / 进程注入的同名变量。配置必须落在 `.env`，或确保部署环境没有 `.env` 文件（Phinx CLI 在 `phinx.php` 里按同一优先级读取，见对照测试 `tests/Unit/PhinxConfigTest.php`）
- **`APP_ENV=production` 启动守卫**（`app\bootstrap\ProductionGuard`）：`APP_ENV=production` 时每个 Worker 启动与 `start`/`reload`/`migrate` 预检校验 JWT_ACCESS_SECRET、SCOPED_TOKEN_SECRET、IDENTITY_BAN_MARKER_SECRET、SAFETY_FINGERPRINT_SECRET 非空、≥32 字节且不是 `.env.example` 的开发占位值；DB/Redis 密码非空且非占位值；启用 WS 时 PUSH_APP_KEY 非空非占位且 PUSH_APP_SECRET 非空非占位、≥32 字节；开启微信登录时校验 WECHAT_APP_ID / WECHAT_APP_SECRET 非空非占位；开启 QQ 登录时校验 QQ_APP_ID 非空非占位；`APP_DEBUG=true` 直接拒绝。任一违反即抛异常拒绝启动。`APP_ENV` 非 production 时不做任何校验（本地开发照常）
- **Monitor 与进程数**：`APP_ENV=production` 关闭 Monitor 热重载进程；HTTP/快/慢队列进程数由 `HTTP_WORKER_COUNT`（默认 4）、`QUEUE_FAST_CONSUMER_COUNT` / `QUEUE_SLOW_CONSUMER_COUNT`（默认各 1）调整，WS 与 Crontab 固定 1。Compose 编排与迁移顺序见仓库根 `compose.prod.yaml` 与 README
- **`APP_DEBUG` 必须为 false**：`config/app.php` 的 `debug` 由 `APP_DEBUG` 解析，未设置或无法识别一律按 false。只有显式 `true` / `1` 时未预期异常的原始消息才会进入响应；生产兜底错误固定为「服务器内部错误，请稍后重试」并带 `trace_id`，完整堆栈只进日志
- **`JWT_ACCESS_SECRET`**：留空或少于 32 字节时鉴权接口返回 500（日志里有原因），其余接口不受影响；轮换会使所有 Access Token 立即失效（Refresh Token 不受影响）
- **`IDENTITY_BAN_MARKER_SECRET`**：启用第三方身份前配置。密钥不足 32 字节会阻止依赖封禁标记的流程；更换会导致旧哈希失去匹配能力。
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
- 集成测试（真实 PostgreSQL + Redis，上游为桩）：`tests/Feature/Identity/` 覆盖迁移（空库 / 回滚 / 存量阻断 / 回填后通过）、登录注册重放、注册冲突复用、会话刷新（封禁零写入、严格 JWT 声明）与失效、票据用途与会话绑定、等待上游期间会话失效 / 封禁、绑定冲突、注销与重注册、跨注销封禁与解封、分身管理、设备归属切换、批量作者渲染、限流，以及多进程并发（同一旧 Refresh Token、同一身份并发注册、同一挑战并发消费）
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

测试会 `TRUNCATE TABLE users, banned_identity_markers CASCADE` 并在迁移用例里重建整个 `public` schema，只能指向一次性库。
