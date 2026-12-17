# 00 · 跨模块工程契约

[项目开发总纲](../../PROJECT_SPEC.md)定义架构红线、目录与模块依赖。本页约定跨模块接口、数据库事务、事件、Redis、HTTP 请求边界与 Laravel 风格业务编码规范。

## 模块边界与 Facade

- 同步调用目标模块公开的业务 Facade，并遵循模块的单向依赖。禁止跨模块 `use` 对方的 `Model`，也禁止用 Eloquent 关联、Query Builder 或原生 SQL 直接读写对方的表。[模块单向依赖矩阵](../../PROJECT_SPEC.md#32-模块单向依赖矩阵严禁循环依赖)
- 禁止建立跨模块外键。跨域只保存所需的逻辑标识，并通过所属模块的 Facade 校验和处理生命周期。同一模块内可按业务契约使用外键及级联。
- 其他模块从 `support\Container` 获取 `app\Modules\Identity\Facade\IdentityFacadeInterface`。新发言通过 `assertAuthorAllowed()` 校验作者资格，历史展示通过 `renderAuthorsBatch()` 按 `user_id` 或 `persona_id` 批量读取当前资料。公开作者数据须经 `AuthorPresenter` 白名单渲染，推送凭据只供内部使用。[Identity 规范](01-identity.md)

## PostgreSQL 行锁顺序

同一事务需要锁多张表时，按下表顺序获取有需要的锁。显式行锁、`UPDATE`、`DELETE`、级联和 Upsert 都要纳入顺序评估。

| 顺序 | 表 | 约定 |
| --- | --- | --- |
| 1 | `users` | 账号状态与相关写入共用用户行作为并发锁 |
| 2 | `user_refresh_tokens` | 涉及会话复核、轮换或吊销时，在锁住用户后处理 |
| 在 `user_refresh_tokens` 之后 | `user_push_devices` | 绑定上报按 `users → user_refresh_tokens → user_push_devices` 复核；单会话退出与全端退出在锁会话后同事务删除匹配绑定 |
| 3 | `user_social_identities` | 有会话锁时，在会话之后锁绑定。批量锁同一用户的绑定按 `provider` 排序 |
| 4 | `banned_identity_markers` | 与绑定同事务写入时，先处理绑定，再写封禁标记 |
| 在 `users` 之后 | `personas` | 分身写入先锁用户，再操作分身，以串行处理常驻分身数量检查 |

外部 HTTP、Redis 读写（包括消费或签发票据）等网络 I/O 严禁放在持有 PostgreSQL 行锁的事务内。需要上游凭据时先完成外部验证，拿到行锁后复核可能已变化的账号、会话或绑定状态。依赖事务结果的票据签发或通知在提交后执行。

Safety 模块的并发约定：

| 表 | 约定 |
| --- | --- |
| `user_blocks` | 同一真实用户对与 Chat 共用 PG 事务咨询锁 `DbLock::advisoryXactLock("user-pair:{较小 id}\|{较大 id}")`（`SafetyFacadeInterface::lockUserPair()`，与载体 pair_key 的来源域区分）：拉黑写入（复合主键唯一约束兜底 409）、解除拉黑（先非锁定读取定位用户对，拿锁后复核本人记录再删）与 Chat 的建聊 / 发送 / 亮相 / 已读在同一锁协议内串行；双向拉黑判定直查 PostgreSQL（无缓存层）；授权判定在锁内直查本表真值，无派生镜像状态。Chat 侧锁顺序：用户对咨询锁 → 发起方 `users` → `personas` → `cans` / `conversations` 行锁 → 写成员 / 消息（详见 [Chat 并发约定](05-chat.md#5-锁协议与事务边界chat--safety-共用)） |
| `reports` | 举报与异步机审在 `DB::transaction()` 事务体开头调用 `app\support\DbLock::advisoryXactLock("{target_type}:{target_id}")`（PostgreSQL 事务级咨询锁，事务提交或回滚时自动释放；`target_id` 经 HTTP / 队列入口验证并小写归一化，锁键不因大小写分裂），串行同一目标的举报写入、阈值判定与异步机审（`ModerationService` 共用同一锁键），多进程并发下自动处置精确触发一次；重复举报靠 `(reporter_id, target_type, target_id)` 唯一约束兜底为 409 |

Can 模块的并发约定（发言写路径锁顺序 `users` → `personas` → `cans` → `can_participants` / `comments` / `can_likes`）：

| 表 | 约定 |
| --- | --- |
| `cans` | 发布在单事务内经 `IdentityFacadeInterface::assertAuthorAllowedForWrite()` 锁用户行校验后创建罐头与楼主 participant；删除 / 评论 / 共鸣先锁父罐行（`lockForUpdate`）复核可见性再写入，计数增减与实际变化同事务原子更新 |
| `can_participants` | 首次发言写入一次，PK (can_id, user_id) 兜底；楼主由 `cans.author_user_id` 匹配推导，不持久化标记 |
| 列表读 | 可见性与双向拉黑全部库侧过滤（对端集合一次批量读后 `whereNotIn`），keyset 游标绑定查询域，不存在分页后过滤的空缺页 |

## 提交后事件

- 反向联动由 `webman/event` 处理。发送端按 `<module>.<action>` 命名，通过 `Event::emit()` 传递最少的内部标识。监听器在 `config/event.php` 注册。
- 由事务内的状态变更触发事件时，用 `DB::afterCommit()` 注册发布回调。最外层事务提交后才发布，回滚时不发布。实时踢线的事件与投递语义见[实时通信规范](02-realtime.md#identity-踢线联动)。
- 当前已定义的提交后事件清单（载荷只含内部标识，跨模块联动方在 `config/event.php` 注册监听）：

| 事件 | 载荷 | 发布方 / 说明 |
| --- | --- | --- |
| `identity.session_revoked` | `{user_id, sid, reason}` | Identity 单会话退出 |
| `identity.user_sessions_revoked` | `{user_id, sid: null, reason}` | Identity 全端退出、封禁、注销 |
| `identity.user_deleted` | `{user_id}` | Identity 账号注销提交后；Safety 监听清理双向拉黑 |
| `safety.content_auto_moderated` | `{target_type, target_id, action}` | Safety 举报达阈值自动处置提交后；Can 监听维护捞罐池投影（CAN 暗隐藏移出、COMMENT 折叠重算父罐） |
| `can.commented` | `{recipient_id, can_id, comment_id}` | Can 直接评论他人罐头提交后；Notification 监听幂等落库 `CAN_COMMENTED` 并触发在线刷新 |
| `can.replied` | `{recipient_id, can_id, comment_id, reply_to_id}` | Can 回复他人评论提交后；Notification 监听幂等落库 `COMMENT_REPLIED` 并触发在线刷新 |
| `can.liked` | `{recipient_id, can_id, actor_id}` | Can 首次有效共鸣他人罐头提交后；Notification 监听幂等落库 `CAN_LIKED` 并触发在线刷新 |

## 运行时

- Webman 与单机 `webman/push` 统一使用 `Workerman\Events\Event`，慢 I/O 由独立队列进程池处理。实时推送的内部 HTTP API 仅绑定 `127.0.0.1`。[实时通信规范](02-realtime.md)
- 进程数可经环境变量调整（留空用默认值，须为正整数）：HTTP `HTTP_WORKER_COUNT`（默认 4）、快/慢消费者 `QUEUE_FAST_CONSUMER_COUNT` / `QUEUE_SLOW_CONSUMER_COUNT`（默认各 1）；WS 与 Crontab 固定 1。`APP_ENV=production` 时启动守卫拒绝弱密钥/调试开关并关闭 Monitor 进程（[部署约束](01-identity.md#72-部署约束)）。Compose 编排基线与各环境叠加命令见仓库根 `compose*.yaml` 与 README。

## Redis 键

HTTP 限流规则统一放在 `config/rate_limit.php`。路由通过 `new RateLimitMiddleware('chat.send')` 选择场景。每条规则包含 `by`（ip 或 user）、`limit`（次数）和 `window`（秒），后两项均为正整数。用户规则必须在认证后执行。相同场景、相同主体共享窗口，完整键如 `fogport:rl:sliding:chat.send:user:10001`。IP 规则使用 `Request::clientIp()`，见 [代理部署](../../README.md#http-受信代理)。

- 业务 `default` 连接自动添加 `fogport:`，调用方只传逻辑键名，例如 `auth:ticket:{kind}:{nonce}`。队列插件使用独立配置，默认前缀同为 `fogport:`。

## HTTP JSON 入参

带 JSON 请求体的 HTTP 端点在控制器边界统一走两层校验：`app/support/Http/JsonInput.php` 守住严格的 JSON 边界，`app/support/Http/Validator.php` 用 `illuminate/validation` 做声明式字段校验。

### 严格 JSON 边界（JsonInput）

| 方法 | 校验 |
| --- | --- |
| `body()` | 只接受 `application/json` 或 `application/*+json`，可带媒体类型参数。顶层必须是 JSON 对象，允许 `{}`。缺失或非法媒体类型、表单、非法 JSON、列表、标量和 `null` 均拒绝 |
| `rejectUnknownFields()` | 使用端点字段白名单拒绝额外顶层字段，包括值为 `null` 的字段 |
| `requireString()` / `requireUuid()` | 供装配规则前必须先单独取值的字段使用（如决定后续字段名的 `provider`），语义与下表规则一致 |

直接解析原始请求体，以区分空对象、空列表和解析失败。

### 声明式校验（Validator）

```php
$data = Validator::validateJson($request, [
    'provider' => ['required', 'string', 'no_ctrl', 'max:16', 'regex:/^[a-z]{2,16}$/'],
    'purpose' => ['required', 'string', 'no_ctrl', 'max:16'],
]);
```

- `validate(array $data, array $rules, array $messages = [])`：自动调用 `JsonInput::rejectUnknownFields($data, array_keys($rules))` 拒绝未声明字段（含显式 `null`）；校验失败抛 `BusinessException(INVALID_PARAM, 首条错误消息, 400)`；返回 `validated()`——只含声明过且出现在请求里的字段。
- `validateJson(Request $request, array $rules, array $messages = [])`：先按 `JsonInput::body()` 的严格边界解析 JSON，再走 `validate()`。
- **返回值适配 PATCH 补丁**：显式 `null` 保留、缺省键不出现。可空清空字段用 `nullable`（显式规则遇 `null` 跳过）+ 控制字符规则；「提交即必须非空」的字段用隐式 `filled` / `required`；可空字段拒绝空串用隐式 `non_empty` 配合入口先 `trim`。
- **严格类型规则**（内置注册，进程内只构建一次工厂）。**必须用 `extendImplicit()` 注册**：illuminate/validation 把 `''`、`'   '`、`"\t"`（trim 后为空）一律视同空值，带 `nullable` 的字段会跳过所有非隐式规则——用 `extend()` 注册的严格规则会被空串绕过，把 `''` 直接打进数据库。所有自定义规则统一语义：**字段缺省或显式 `null` 放行**（交由 `required` / `filled` / `nullable` 裁决）；**字段一旦出现且不为 `null`，一律严格执行**（空串、纯空白、`false`、`0` 都不豁免）：

| 规则 | 出现且非 `null` 时的校验 |
| --- | --- |
| `strict_int` / `strict_bool` | 只接受 JSON 原生整数 / 布尔；`gender` 拒绝 `"1"`、`true`、`1.0`、`""`、`"  "`，`is_ephemeral` 拒绝 `"true"`、`1`（`0` / `false` 是合法原生值，放行） |
| `no_ctrl` | 有内容（trim 后非空）且拒绝 ASCII 控制字符（含 DEL，`\x00-\x1F\x7F`） |
| `no_ctrl_except_newline` | 有内容的多行文本：允许换行（`\x0A`），拒绝其余控制字符 |
| `no_cc` | 有内容且按 UTF-8 码点拒绝 Unicode Cc 控制字符（含 C1 区，如 U+0085），推送频道鉴权使用 |
| `uuid36` | 带连字符的 36 字符 UUID 字符串，保留输入大小写；版本与归属由业务校验 |
| `non_empty` | 有内容且非纯空白（与 `required` 的空值定义一致）；非字符串视为非空，类型交给 `string` 等规则 |

- 默认错误消息由 `ArrayLoader` 内置（零文件加载），形如「参数 X 缺失或格式错误」；字段级差异用 `字段.规则` 键在 `$messages` 覆盖（如 `'gender.strict_int' => '性别取值无效'`）。
- 依赖注入：`Validator::factory()` 进程内复用同一 `Validation\Factory`（Worker 常驻内存，规则注册只发生一次），工厂与规则无请求态。

通用校验失败返回 HTTP 400 和 `INVALID_PARAM`。控制器仍负责业务字段语义（枚举取值、资源存在性、权限），Webman 会把缺省字段不出现的 `validated()` 结果直接传给 Service。

`POST /v1/push/auth` 同时接受 Pusher 客户端默认的 URL 编码表单，成功响应直接返回顶层 `auth`。两种请求格式共享字段白名单和校验规则，错误使用统一信封。详见[实时通信规范](02-realtime.md)。

## Laravel 风格业务编码规范

运行框架是 Webman（Event 常驻内存），业务代码统一 Laravel 风格。总纲的[组件对照表与容器铁律](../../PROJECT_SPEC.md#33-webman-底座--laravel-风格业务逻辑规范)是硬约束，本节是日常编码细则。

### 控制器

- 构造函数注入自己真正用到的 Service（`public function __construct(private readonly PersonaService $personas)`），**禁止**手工 `new` Service 或保留装配基类；控制器每请求由容器 `make()` 重建，属性天然请求隔离。
- 入参校验一律 `Validator::validate()` / `validateJson()`；规则常量收拢为类常量，字段名映射类逻辑（如平台 → 凭据字段）收拢到模块内极薄的静态 helper。
- 需要先 `trim` 再按修剪值校验长度的字段（昵称、简介、分身标签），在调用 Validator 前完成归一化。

### Eloquent

- **同模块内按场景合理选型**：常规单表/关联读写与简单 `where` 条件直接用 Eloquent 模型（`Model::query()`）和模型关联表达；语义清晰、可跨场景复用的过滤条件（如 `scopeActive()`、`scopeInSea()`、`scopeDeliverable()`）沉淀为 Local Scope（不为一次性简单条件强行建 Scope）；同模块内的复杂连接、聚合、统计或批量操作允许使用 Query Builder（`Model::query()` 或同模块 `DB::table()`）与绑定参数的参数化查询，**严禁字符串拼接 SQL** 或向原生片段传入未绑定用户输入。
- **跨模块与事务边界**：**严禁跨模块 `use` 对方 `Model` 或使用 Query Builder / 原生 SQL 直接读写其他模块的表**（跨模块交互只能走对方公开 `Facade` 与提交后事件）；`DB::transaction()` / `DB::afterCommit()` 与经 `app\support\DbLock::advisoryXactLock()` 收口的 PostgreSQL 事务级咨询锁（`app/support/DbLock.php` 是全站唯一允许的 `DB::select` 封装点）保留原边界。
- **显式并发路径**：Scope 只承载纯过滤语义，不封装并发控制；`lockForUpdate`、唯一约束冲突捕获（`UniqueConstraintViolationException` → 409）、按主键分批删除等并发关键路径保持显式模型查询，并维持[行锁顺序](#postgresql-行锁顺序)与注释说明。
- 查询构造器绑定时间一律用带偏移的 ISO 字符串（见 `TokenService::dbTime`），Scope 的 `$now` 参数同样只收该格式；模型自身的写入时间由 `$dateFormat`（带微秒与偏移）控制。

### 容器装配（config/container.php）

- 新 Service 上线时在组合根声明生命周期：无状态 → `singleton`；持有连接、按操作延迟解析连接或在请求间不共享（及依赖此类服务的上层）→ `bind`。判据见总纲 [3.3.2](../../PROJECT_SPEC.md#332-常驻内存容器装配铁律)，**宁 bind 勿 singleton**。
- 构造函数签名即依赖声明：`array $config` 等标量依赖无法自动装配，需在组合根写显式闭包；全类依赖的服务可自动装配。
- 队列消费者、Crontab、事件监听器等非 HTTP 入口同样经 `support\Container` 解析 Service，保持同一套装配。
