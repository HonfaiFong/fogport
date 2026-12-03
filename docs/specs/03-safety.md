# 03 · Safety 模块设计：穿透拉黑、举报众包处置、敏感词与设备指纹封禁

> 状态：已实现双向拉黑、举报与阈值自动处置、敏感词初筛、设备指纹封禁与异步机审入口。
> `GET /v1/users/{userId}` 随本模块开放（见 [Identity](01-identity.md)）。

## 1. 范围

**已实现**

- 穿透马甲拉黑：客户端只传载体（`CAN` / `COMMENT` / `CONVERSATION`）与载体 ID，后端经解析器反查真实用户写入 `user_blocks`
- 拉黑列表（游标分页，脱敏标签）与解除拉黑；双向拉黑判定直查 PostgreSQL（单目标双向 exists / 批量一次 `involving` 并集读，无缓存层，UUID 入参统一小写归一化）
- 举报：`POST /v1/reports`，权重取举报者 `trust_score`（保底 1）；同一目标累计权重达阈值时，在同一事务内自动处置并结案
- 自动处置：`CAN` → `SHADOW_HIDDEN`（暗隐藏）、`COMMENT` → `FOLDED`（折叠）、`CONVERSATION` → 不自动处置（仅人工复核）
- `DbLock::advisoryXactLock` 载体级 PG 事务咨询锁在事务体内串行同一目标的举报写入与阈值判定，多进程并发下精确触发一次
- 敏感词归一化 + 内存 DFA 初筛（供 Can 等下游模块经 Facade 调用）
- 设备指纹封禁：HMAC-SHA256 归档到 `banned_fingerprints`，跨注销生效
- 异步机审入口：`moderation-normal` 队列 → `ModerationService`（当前 `NullModerationProvider` 占位，不判定违规）
- 账号注销联动：监听 `identity.user_deleted` 清理双向拉黑关系

**明确不做 / 待定（发布契约）**

| 事项 | 现状与处理 |
| --- | --- |
| `USER` 载体拉黑 | **绝对不做**。公开主页不提供拉黑入口，接口白名单直接拒绝 `target_type: USER`（400），前端严禁传目标 `user_id` |
| 三方机审 Provider | `NullModerationProvider` 占位（一律判定无违规）。接入后实现 `ModerationProviderInterface::inspect()` 并替换组合根绑定 |
| 人工复核后台 | `reports` 已沉淀数据，Admin 模块的复核队列与解封操作后续实现 |
| `CAN` / `COMMENT` / `CONVERSATION` 的解析器与处置器 | 本模块只定义契约（`TargetResolverInterface` / `ReportModerationHandlerInterface`），由 Can / Chat 模块在各自的组合根注册；未注册的载体按「目标不存在」404 |
| 解封设备指纹的管理入口 | 服务方法（`liftDeviceBan`）已就绪，等待 Admin 接口 |

## 2. 数据模型

迁移：

| 版本 | 类 | 作用 |
| --- | --- | --- |
| `20261203010000` | `CreateUserBlocks` | 新建 `user_blocks` |
| `20261203020000` | `CreateReports` | 新建 `reports` |
| `20261203030000` | `CreateBannedFingerprints` | 新建 `banned_fingerprints` |

三张表都**不建立指向 `users` 的外键**（跨模块零外键，见[工程契约](00-conventions.md#模块边界与-facade)）：账号生命周期由事件（`identity.user_deleted`）驱动清理，封禁标记必须在账号注销后继续生效。

`user_blocks`：

| 列 | 说明 |
| --- | --- |
| `id` | UUIDv7；有唯一索引 `uk_user_blocks_id`，解除拉黑按 `id` 定位，列表输出该 ID 作为游标键 |
| `blocker_user_id` + `blocked_user_id` | 复合主键 `(blocker_user_id, blocked_user_id)`，天然防重复拉黑；`CHECK (blocker_user_id <> blocked_user_id)` 禁自拉黑 |
| `source_context` | JSONB：`{source_type, display_label}`。`display_label` 是解析器给出的脱敏标签，禁止包含对方昵称或任何可反推身份的信息 |
| `created_at` | timestamptz |

索引：反向联合 `idx_user_blocks_blocked_blocker (blocked_user_id, blocker_user_id)`（查「谁拉黑了我」）；分页 `idx_user_blocks_blocker_created (blocker_user_id, created_at DESC, id DESC)`（keyset 游标）。

`reports`：

| 列 | 说明 |
| --- | --- |
| `id` | UUIDv7 |
| `reporter_id` | 举报者账号 UUID |
| `target_type` / `target_id` | 载体类型与载体 ID |
| `target_user_id` | 解析出的底层真实用户（处置与人工复核按人聚合） |
| `reason` | `YP` / `HARASSMENT` / `AD` / `PORN` |
| `weight` | smallint，举报者当时的信任分（保底 1）；快照写入，不随信任分回溯 |
| `status` | smallint，`1` = 有效举报（参与权重累计），`2` = 已随自动处置结案 |
| `created_at` / `updated_at` | timestamptz |

约束与索引：`UNIQUE(reporter_id, target_type, target_id)`（`uk_reports_reporter_target`，重复举报 409）；`idx_reports_target_status (target_type, target_id, status)`（阈值累计）；`idx_reports_target_user_created (target_user_id, created_at DESC)`（按人聚合）；`idx_reports_status_created (status, created_at DESC)`（复核队列）。

`banned_fingerprints`：

| 列 | 说明 |
| --- | --- |
| `id` | UUIDv7 |
| `type` | `DEVICE_ID`（当前唯一类型） |
| `value_hash` | `HMAC-SHA256(secret, "DEVICE_ID:" . deviceId)` 的 64 位十六进制。**只存哈希**，原始设备标识不落库 |
| `source_user_id` | 来源账号，仅审计与按账号解封用 |
| `reason` / `expires_at` / `lifted_at` / `created_at` | 同 `banned_identity_markers` 语义：重复登记保留永久或最晚 `expires_at`，解封写 `lifted_at` |

部分索引：`uk_banned_fingerprints_active ON banned_fingerprints (type, value_hash) WHERE lifted_at IS NULL`；`idx_banned_fingerprints_expires (expires_at) WHERE lifted_at IS NULL AND expires_at IS NOT NULL`；`idx_banned_fingerprints_source_user (source_user_id)`。

## 3. 双向拉黑判定（直查 PostgreSQL）

- 拉黑是**单向写入、双向生效**：A 拉黑 B 后，A 与 B 在海列表、捞罐头、评论区、闪聊、私聊、公开主页中互相不可见（各消费方经 `SafetyFacadeInterface::isMutuallyBlocked()` / `filterAllowedUserIds()` 判定）。
- **无缓存层**：判定与过滤一律直查 PostgreSQL（经 `UserBlock` Eloquent 表达），读写同源、提交即可见，不存在缓存一致性窗口；历史版本遗留的 `fogport:block:rel:{user_id}` Redis 键不再被读写，无需迁移或清理。
- **读路径**：`isMutuallyBlocked(a, b)` 走 `between` scope 单目标 exists——`a→b` 命中复合主键 `(blocker_user_id, blocked_user_id)`、`b→a` 命中反向联合索引 `idx_user_blocks_blocked_blocker`；`getMutuallyBlockedUserIds(userId)` 与 `filterAllowedUserIds(viewer, candidates)` 共用一次 `involving` 双向并集读，得到对端集合后内存过滤，输出保留候选原值与原序。
- **UUID 归一化**：PostgreSQL 的 UUID 比较不区分大小写，但 PHP 侧比较与锁键字节区分——判定入参、关联输出一律 `strtolower`，大写形式访问与全小写等价（`a === b` 按小写比较后恒 false）。
- **一致性**：写入（拉黑）、解除、注销清理不再有缓存失效动作；拉黑 / 解除提交后广播 `safety.user_blocked` / `safety.user_unblocked` 事件供跨模块联动。
- **用户对锁协议**：拉黑写入与解除拉黑在各自事务体开头取与 Chat 共用的 PG 事务咨询锁
  `lockUserPair()`（键为排序后的用户对，与载体 pair_key 来源域区分）；解除拉黑先非锁定读取
  定位用户对（锁键），拿锁后复核本人记录再删，存续与归属的裁决都在锁内。详见 [Chat 并发约定](05-chat.md#5-锁协议与事务边界chat--safety-共用)。
- 判定语义：`isMutuallyBlocked(a, b)` = 存在任一方向的 `user_blocks` 行；`getMutuallyBlockedUserIds(userId)` 返回全量关联对端（小写）；`filterAllowedUserIds(viewer, candidates)` 过滤与 viewer 双向拉黑的候选（比较不区分大小写，输出保留原候选值与顺序）。

## 4. 举报与众包自动处置（罐头英雄）

1. `submit()` 先经解析器反查目标（未注册载体或载体不存在 → 404），禁止自举报（400 `INVALID_PARAM`）。
2. 权重经 `IdentityFacadeInterface::getTrustScore()` 在事务外取得，保底 `max(1, score)`。
3. 在 `DB::transaction()` 事务体开头调用 `DbLock::advisoryXactLock("{target_type}:{target_id}")` 取载体级 PostgreSQL 事务级咨询锁（`pg_advisory_xact_lock`，事务提交或回滚时自动释放）：同一目标的举报写入、阈值判定与异步机审（见 7）共用这把锁，全程串行。没有这把锁，两个并发举报可能都读到「未达阈值」导致漏触发，或异步机审与众包举报并发命中同一目标导致重复触发。
4. 写入 `reports`；`(reporter_id, target_type, target_id)` 唯一冲突 → 409 `REPORT_DUPLICATED`（30004）。
5. 仅当载体注册了处置器且 `supportsAutoModeration() === true`（`CAN` / `COMMENT`；`CONVERSATION` 恒为 false）时，累计 `status = 1` 的举报权重；**达到阈值（默认 100）在同一事务内**调用 `applyAutoModeration(targetId)`：
   - `CAN` 返回 `SHADOW_HIDDEN`（作者自见、他人不可见、移出捞罐池——由 Can 模块的处置器实现）
   - `COMMENT` 返回 `FOLDED`（折叠展示）
   - 处置成功（返回非空动作）后，将该目标全部 `status = 1` 的举报置 `status = 2` 结案，并在 `DB::afterCommit()` 发布 `safety.content_auto_moderated`
   - 处置器返回 `null`（如内容已被删除）时，举报保留 `status = 1`，等待人工复核
6. 响应只返回 `{id, target_type, target_id, status}`，**不暴露累计权重**（防止探测阈值进度）。
7. `CONVERSATION` 举报只落库，供人工复核会话内容，不触发任何自动处置。

## 5. 敏感词初筛（SensitiveWordFilter）

供发言入口（Can 等）经 `SafetyFacadeInterface::assertTextSafe()` 在落库前调用：

- **归一化**：去除零宽字符（U+200B–U+200F、U+2060–U+206F、U+FEFF）→ 兼容归一化（有 `Normalizer` 扩展用 `FORM_KC`，否则纯 PHP 降级表处理全半角 FF01–FF5E 与全角空格）→ `mb_strtolower`。`"赌\u{200B}博"`、`"ＧＵＮ"` 与 `"gun"` 都能命中。
- **匹配**：内存 DFA 字典树（构建一次，进程内复用）；匹配途中允许跳过词间常见空白与标点干扰符（如 `赌。博`、`赌 博`）。
- **出站零泄露**：命中抛 `BusinessException(30001 CONTENT_BLOCKED, '内容包含违规词汇，请修改后重试', 400)`，绝不回显命中词或位置。
- 词表来自 `config('safety.sensitive_words')`，配置项整体覆盖默认词表。

## 6. 设备指纹封禁（DeviceFingerprintService）

- 密钥 `SAFETY_FINGERPRINT_SECRET` 必须不少于 32 字节（`HmacSigner` 在调用时强制）；更换密钥会使旧哈希失去匹配能力，与 `IDENTITY_BAN_MARKER_SECRET` 一样需长期稳定保管。
- `hash(deviceId) = hash_hmac('sha256', 'DEVICE_ID:' . deviceId, secret)`；`isDeviceBanned()` 查生效标记（未解封且未过期）。
- `banDevice()` 经 `lockForUpdate` 锁查合并，无记录时创建、唯一约束冲突则重试：重复登记保留永久封禁或最晚 `expires_at`；`liftDeviceBan()` 写 `lifted_at`。
- 与第三方身份封禁标记（Identity 的 `banned_identity_markers`）职责分离：设备指纹归 Safety，第三方身份归 Identity。

## 7. 接口

前缀 `/v1`，统一[响应格式](../../PROJECT_SPEC.md#71-统一响应格式)与[JSON 入参约定](00-conventions.md#http-json-入参)。除特别说明外全部需要登录态。

| 方法与路径 | 请求体 / 参数 | 成功 |
| --- | --- | --- |
| `POST /blocks/by-target` | `{target_type: CAN\|COMMENT\|CONVERSATION, target_id: uuid}` | **201**：`{id, source_type, display_label, created_at}` |
| `GET /blocks` | `?limit=`（默认 20，最大 50）、`?cursor=` | **200**：`{items: [{id, source_type, display_label, created_at}], next_cursor}` |
| `DELETE /blocks/{blockId}` | 无 | **204** |
| `POST /reports` | `{target_type, target_id: uuid, reason: YP\|HARASSMENT\|AD\|PORN}` | **201**：`{id, target_type, target_id, status}` |

- 列表只输出脱敏标签与时间（`source_type` / `display_label` / `created_at`），**绝不输出** `blocked_user_id` / `blocker_user_id` 或对方昵称（`BlockPresenter` 白名单）。
- 重复拉黑 409 `30002`；自拉黑 400 `30003`；删除他人（或不存在 / 非法 UUID）的拉黑记录一律 404，不区分原因。
- 解析失败（载体未注册、载体不存在）统一 404，不区分「未注册」与「已删除」。
- `GET /v1/users/{userId}`（Identity 模块）：需登录态；非法 UUID、双向拉黑、账号不存在或已封禁统一 404，经 `ProfilePresenter` 输出六个公开资料字段。

## 8. 错误码（Safety 3xxxx）

| 码 | HTTP | 含义 |
| --- | --- | --- |
| `30001 CONTENT_BLOCKED` | 400 | 敏感词命中（文案固定，不回显命中词） |
| `30002 ALREADY_BLOCKED` | 409 | 目标用户已在拉黑列表中 |
| `30003 CANNOT_BLOCK_SELF` | 400 | 不能拉黑自己（穿透解析后底层用户就是发起者） |
| `30004 REPORT_DUPLICATED` | 409 | 同一用户对同一目标重复举报 |

通用错误沿用 1xxxx：`INVALID_PARAM`（400，含 `target_type: USER`、非法枚举、未知字段、非法游标）、`NOT_FOUND`（404）、`RATE_LIMITED`（429）。

## 9. 限流

`RateLimitMiddleware` 已泛化为按配置组取阈值（`configGroup` / `keyNamespace` 构造参数），Identity 场景键名 `fogport:rl:sliding:auth:{scene}:{key}`；Safety 场景键名 `fogport:rl:sliding:safety:{scene}:user:{userId}`，全部按用户计数（排在 `AuthMiddleware` 之后）：

| scene | 默认阈值 | 覆盖 |
| --- | --- | --- |
| `block` | 30 / 分钟 | `POST /blocks/by-target`、`DELETE /blocks/{blockId}` |
| `report` | 20 / 分钟 | `POST /reports` |

## 10. 配置（`config/safety.php`）

| 键 | 默认值 | 说明 |
| --- | --- | --- |
| `fingerprint_secret` | `env('SAFETY_FINGERPRINT_SECRET', '')` | 设备指纹 HMAC 密钥，≥ 32 字节；留空时设备封禁流程在调用阶段抛异常 |
| `auto_moderation_threshold` | `100` | 触发自动处置的有效举报权重阈值 |
| `sensitive_words` | 内置基础词表 | 敏感词全量列表，配置整体覆盖 |
| `rate_limit.block` / `rate_limit.report` | 30/60 与 20/60 | 限流阈值 |

容器装配铁律：Safety 全部服务（`TargetRegistry` / `SensitiveWordFilter` / `DeviceFingerprintService` / `BlockService` / `ReportService` / `NullModerationProvider` / `ModerationService` / `SafetyFacadeInterface` / `UserBlockCheckerInterface`——Identity 契约的 Safety 实现）都是无状态单例 `singleton`：拉黑判定直查 PostgreSQL，模块内不持任何连接，事务锁已收口到 `app\support\DbLock`。

**跨模块 Facade**（`SafetyFacadeInterface`，其他模块一律经它调用，禁止直接 `use` Safety 的 Service）：`isMutuallyBlocked()` / `getMutuallyBlockedUserIds()` / `filterAllowedUserIds()`（双向拉黑）、`assertTextSafe()`（敏感词初筛）、`isDeviceBanned()` / `banDevice()` / `liftDeviceBan()`（设备指纹封禁，供 Admin 等后续模块使用）。

## 11. 事件

提交后事件（`DB::afterCommit()` 发布，见[工程契约](00-conventions.md#提交后事件)）：

| 事件 | 载荷 | 说明 |
| --- | --- | --- |
| `safety.user_blocked` | `{blocker_user_id, blocked_user_id, block_id}` | Chat 监听据当前 PG 关系封闭该用户对的活跃私聊（任一方向仍有拉黑才封闭，陈旧事件不重新封闭） |
| `safety.user_unblocked` | `{blocker_user_id, blocked_user_id, block_id}` | Chat 监听据当前 PG 关系在最后一个方向解除时恢复原会话（双向已无拉黑才恢复） |
| `safety.content_auto_moderated` | `{target_type, target_id, action}` | Can 监听移出捞罐池 / 刷新可见性（待 Can 实现） |

监听事件：

| 事件 | 处理 |
| --- | --- |
| `identity.user_deleted` | `CleanupBlocksOnUserDeleted` → `BlockService::cleanupForDeletedUser()` 删除双向拉黑关系 |

## 12. 测试

- 单元（不联网）：敏感词归一化与 DFA（`tests/Unit/Safety/SensitiveWordFilterTest`）、`BlockPresenter` 白名单、设备指纹哈希、`RateLimitMiddleware` 泛化与向下兼容、组合根装配契约（`ContainerTest`）。
- 集成（真实 PostgreSQL + Redis，遵循 `IDENTITY_TEST_*` 门控，库名必须含 `test`）：`tests/Feature/Safety/` 覆盖三张表的迁移与回滚、拉黑全流程（双方向拉黑 / 解除后读取、UUID 大小写归一化、遗留 Redis 缓存干扰回归、防越权、事件联动注销清理）、举报阈值与载体级事务咨询锁的并发精确触发（含大小写混用多进程）、队列 / HTTP 入口的 UUID 归一化与非法消息边界、设备指纹封禁、公开主页的双向拉黑 404 与恢复、真实路由边界（严格 JSON、拒绝 `USER`、限流 429、未登录 401）。
