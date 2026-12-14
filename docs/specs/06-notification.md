# 06 · Notification 模块设计：站内互动通知与实时刷新

> 状态：已实现站内互动通知（评论、回复、共鸣）、幂等落库、隐私与实时可见性裁决（`CanNotificationFacadeInterface`）、通知列表与分类未读计数、单条/批量/全部已读、以及多端在线刷新提醒（`notification-realtime` 队列与 `NOTIFICATION_SYNC_REQUIRED` 帧）。人工审核、运营公告、厂商离线推送（`push-high`）、推送偏好与历史互动补发均后置。

## 1. 范围

**已实现**

- 互动触发（提交后事件）：
  - `can.commented`：直接评论他人罐头 → 通知罐头作者（`CAN_COMMENTED`），自评不通知。
  - `can.replied`：回复他人评论 → 仅通知被回复评论作者（`COMMENT_REPLIED`），不额外通知楼主；回复楼主也仅生成一条 `COMMENT_REPLIED`；回复自己不通知任何人（不降级通知楼主）。
  - `can.liked`：共鸣他人罐头 → 通知罐头作者（`CAN_LIKED`），自赞不通知；同一操作者对同一罐头终身最多一条记录，取消共鸣不撤销历史记录，再次共鸣不再重复提醒。
  - 所有自互动判定均基于底层真实账号 ID（`user_id`），同一账号不同分身或真身/分身互评均不产生通知。
- HTTP 接口（前缀 `/v1`，统一登录态与响应信封）：
  - `GET /v1/notifications`：按 `(created_at DESC, id DESC)` keyset 翻页，实时批量校验来源可见性与双向拉黑，失效项以脱敏占位返回。
  - `GET /v1/notifications/unread-count`：PG 实时分组统计未读数（`total`、`comments`、`replies`、`likes`，含失效占位）。
  - `POST /v1/notifications/read`：单条 / 批量（1–100 条）标为已读，条件更新幂等无副作用。
  - `POST /v1/notifications/read-all`：单条条件 UPDATE 按语句快照将本人当前全部未读置为已读。
- 在线刷新提醒：`notification-realtime` 快速队列（`consumer_fast` 进程池）推送 `NOTIFICATION_SYNC_REQUIRED`（空对象 `data: {}`）至 `private-user-{user_id}`。关闭 WS 或快速队列时 HTTP 流程完整可用。
- 历史数据：仅从启用后新发生的有效互动开始计算（首次共鸣按启用后首次有效新增计算）。
- 私聊提醒继续独立使用 [Chat 的已读水位与未读数](05-chat.md)，不复制消息、不重复计数。

**待实现（后续里程碑，勿虚报）**

| 事项 | 现状 |
| --- | --- |
| 离线厂商推送（`push-high` 队列与 `PushChannelInterface`） | 后置 |
| 推送偏好设置 / 免打扰 | 后置 |
| 人工审核结果通知与运营公告 | 后置 |
| 历史互动数据补发与账号注销后的物理清理调度 | 后置（注销后本人 401 不可读，清理周期与账号保留策略统一制定） |

## 2. 模块边界与依赖

在 [总纲 §3.2](../../PROJECT_SPEC.md#32-模块单向依赖矩阵严禁循环依赖) 基础上明确：

- **`Notification → Can`（只读）**：通过 `app\Modules\Can\Facade\CanNotificationFacadeInterface` 批量校验一页通知的跳转目标可用性。Can 内部继续复用既有可见性规则与 Safety 双向拉黑真值。Notification 禁止访问 Can / Safety 表、禁止复用面向建聊的 `CanChatFacade`。
- **`Notification → Identity`（只读）**：经 `IdentityFacadeInterface::isUserActive()` 在实时推送前复核收件人账号活跃状态（封禁 / 注销停止推送）；后续离线 Push 复用其设备推送 Token。
- **零反向依赖**：`Can` 不依赖 `Notification`，仅在写事务提交后经 `webman/event` 发布最小标量事件（`can.commented` / `can.replied` / `can.liked`）。

## 3. 提交后事件与可靠性边界

### 3.1 事件契约

- `CommentService::postComment()` 复用已持锁父罐行，并由 `assertReplyTargetVisible()` 直接返回已校验的目标评论对象以复用其作者，不增加额外查询；保持原有 `users → personas → cans` 行锁顺序与捞罐池投影逻辑。
- `LikeService::like()` 仅在 `insertOrIgnore` 实际新增且完成 `like_count` 更新后注册提交后事件；重复点赞、取消共鸣、校验失败与事务回滚均不触发。
- 事件统一在事务内经 `DB::afterCommit()` 注册，最外层提交后由 `Event::emit()` 发布；闭包只捕获规范化小写 UUID 标量，严禁捕获 `Request`、Eloquent 模型、正文、头像或匿名令牌。
- `config/event.php` 将三个事件分别绑定到 `RecordNotificationOnCanInteraction` 的独立方法（`onCommented` / `onReplied` / `onLiked`），事件名严格限定通知类型，禁止外部指定类型或收件人。监听器无状态，现场经 `support\Container` 解析 `NotificationService`。

| 事件名 | 内部载荷（均为小写 UUID） | 通知类型 | 去重键（`dedupe_key`） | 落库 `payload` 白名单 |
| --- | --- | --- | --- | --- |
| `can.commented` | `recipient_id, can_id, comment_id` | `CAN_COMMENTED` | `comment:{comment_id}` | `{can_id, comment_id}` |
| `can.replied` | `recipient_id, can_id, comment_id, reply_to_id` | `COMMENT_REPLIED` | `comment:{comment_id}` | `{can_id, comment_id, reply_to_id}` |
| `can.liked` | `recipient_id, can_id, actor_id` | `CAN_LIKED` | `like:{can_id}:{actor_id}` | `{can_id, actor_id}` |

评论与回复共用 `comment:` 命名空间，防止同一条评论产生两条通知。`actor_id` 与 `reply_to_id` 仅供内部去重与权限复核，禁止出站返回客户端。

### 3.2 投递与失败语义（内测默认方案）

- **Can 事务回滚**：`DB::afterCommit` 不执行，无通知落库、无队列任务。
- **Can 已提交、通知写入异常**：监听器在通知边界独立捕获 `Throwable`，仅记录事件名、`trace_id` 与异常类名（不记录异常原文、载荷、操作者 ID 或去重键），不中断捞罐池投影等其他 `afterCommit` 回调，不让已提交的互动请求误报失败。进程异常退出可能存在极少量漏记（不承诺必达，不引入 Outbox 表）。
- **通知已落库、队列或 WS 失败**：不回滚通知，仅记录 warning；客户端后续拉取 HTTP 接口即可恢复。
- **重复事件 / 多设备重复已读**：依赖 `(user_id, dedupe_key)` 唯一约束的 `ON CONFLICT DO NOTHING` 与 `WHERE is_read = false` 条件更新，状态永不回退。

## 4. 数据模型

迁移：`20261209010000_create_notifications.php`（`CreateNotifications`，可完整回滚）。

`notifications` 表（零跨模块外键）：

| 列 | 类型与约束 | 说明 |
| --- | --- | --- |
| `id` | `UUID PK` | 应用层 UUIDv7 |
| `user_id` | `UUID NOT NULL` | 收件人逻辑标识 |
| `type` | `VARCHAR(32) NOT NULL` | CHECK：`CAN_COMMENTED` / `COMMENT_REPLIED` / `CAN_LIKED` |
| `dedupe_key` | `VARCHAR(128) NOT NULL` | CHECK 非空；仅内部使用，不出站 |
| `payload` | `JSONB NOT NULL` | CHECK `jsonb_typeof(payload) = 'object'`；仅存来源标识白名单，不存展示快照或正文 |
| `is_read` | `BOOLEAN NOT NULL DEFAULT false` | 已读状态 |
| `created_at` | `TIMESTAMPTZ NOT NULL` | 入站时间（微秒精度，与 keyset 游标对齐） |

唯一约束与索引：

- `uk_notifications_user_dedupe`：`UNIQUE (user_id, dedupe_key)`，原子幂等插入，冲突忽略且不覆盖 `is_read`。
- `idx_notifications_user_created`：`(user_id, created_at DESC, id DESC)`，支撑列表 keyset 翻页。
- `idx_notifications_user_unread_type`：`(user_id, type) WHERE is_read = false`，支撑未读数分组统计与条件已读更新。

## 5. 可见性与隐私裁决

列表每页一次批量调用 `CanNotificationFacadeInterface::resolveNotificationTargetsBatch($viewerId, $queries)`（整页最多 3 次有界查询：批量双向拉黑集合 + 批量罐头 + 批量评论，零 N+1）：

- **罐头可见性**：复用 `CanService` 唯一判定规则——`DELETED` 对所有人不可见；`PRIVATE` / `SHADOW_HIDDEN` 仅罐头作者本人可见；`PUBLIC` 校验读者与罐头作者无双向拉黑。
- **`CAN_COMMENTED`**：罐头可见且属于当前收件人；评论存在、同罐、`STATUS_NORMAL`、评论作者与收件人无双向拉黑 → 返回 `{can_id, comment_id}`。
- **`COMMENT_REPLIED`**：罐头可见；回复评论存在、同罐、`STATUS_NORMAL`、其 `reply_to_id` 与载荷一致且评论作者与收件人无双向拉黑；被引用评论存在、同罐、`STATUS_NORMAL` 且作者确为当前收件人（引用归属与有效性） → 返回 `{can_id, comment_id}`。
- **`CAN_LIKED`**：罐头可见且属于当前收件人；共鸣者 `actor_id` 与收件人无双向拉黑 → 返回 `{can_id}`（不展示共鸣者身份；取消共鸣不影响历史记录）。
- **账号注销裁决**：注销后本人会话被吊销，调用通知 HTTP 接口返回 401 且实时推送跳过不活跃账号；他人查看互动通知时遵循 Can 现行可见性契约——历史罐头与评论仍保留并对他人可见（点击详情由 Can 按「已注销用户」脱敏渲染），因此互动方注销不会把通知变为 `UNAVAILABLE` 占位，仅当载体本身被删除、对非作者暗隐藏、评论折叠或命中双向拉黑时转为占位。
- **失效占位**：任一校验不通过时，`NotificationPresenter` 仅返回 `{id, type: "UNAVAILABLE", created_at, is_read, available: false}`（不含 `target`），保留原有 `is_read` 且允许标记已读；解除限制（如解除拉黑）后按最新权限恢复正常展示。
- **零泄露防线**：严禁直接序列化模型；响应、游标、日志、WS 帧均不得包含 `actor_id`、`dedupe_key`、原始 `payload`、用户正文或未脱敏身份。

## 6. HTTP 接口

前缀 `/v1`，全部挂 `AuthMiddleware`（未登录 401），收件人始终取自登录态。所有端点严格执行参数与字段白名单，拒绝 `user_id` 等未声明参数（400 `INVALID_PARAM`）。

| 方法与路径 | 入参 | 成功响应（`data`） |
| --- | --- | --- |
| `GET /v1/notifications` | `?limit=`（默认 20，整数范围 1–50）、`?cursor=`（可选） | **200**：`{items, next_cursor}` |
| `GET /v1/notifications/unread-count` | 无查询参数 | **200**：`{total, comments, replies, likes}` |
| `POST /v1/notifications/read` | `{"ids":["uuid", ...]}`（JSON 数组，1–100 个 36 位 UUID；重复项归一化去重） | **200**：`{}` |
| `POST /v1/notifications/read-all` | `{}`（空 JSON 对象） | **200**：`{}` |

列表项结构：

```json
{
  "items": [
    {
      "id": "019a0000-0000-7000-8000-000000000001",
      "type": "COMMENT_REPLIED",
      "created_at": "2026-12-14T08:00:00+00:00",
      "is_read": false,
      "available": true,
      "target": {
        "can_id": "019a0000-0000-7000-8000-000000000010",
        "comment_id": "019a0000-0000-7000-8000-000000000020"
      }
    },
    {
      "id": "019a0000-0000-7000-8000-000000000002",
      "type": "CAN_LIKED",
      "created_at": "2026-12-14T07:59:00+00:00",
      "is_read": true,
      "available": true,
      "target": {
        "can_id": "019a0000-0000-7000-8000-000000000010"
      }
    },
    {
      "id": "019a0000-0000-7000-8000-000000000003",
      "type": "UNAVAILABLE",
      "created_at": "2026-12-14T07:58:00+00:00",
      "is_read": false,
      "available": false
    }
  ],
  "next_cursor": null
}
```

补充约定：

- **游标**：复用 `KeysetCursor`，查询域绑定为 `notification:{sha256(viewerId) 前 16 位}`（不携带明文用户 ID），按 `(created_at DESC, id DESC)` 稳定翻页，多取一条判定 `next_cursor`。跨用户或伪造游标返回 400。
- **未读计数**：按原始 `type` 在 PG 实时分组统计（含失效占位），`total = comments + replies + likes`。
- **已读写入**：列表读取不自动已读；`read` 仅更新本人未读匹配项，未知 / 他人 / 已读 ID 均无副作用并统一返回 200 `{}`；`read-all` 单条条件 UPDATE 仅更新语句快照内本人的未读记录，期间新提交的通知保持未读。客户端在写接口成功后重拉 `unread-count`。

## 7. 在线刷新提醒（`notification-realtime` 队列）

- **投递**：仅在新增通知成功（`insertOrIgnore` 影响行数 > 0）或 `read` / `read-all` 实际改变未读状态（条件 UPDATE 影响行数 > 0）时，提交后向 `notification-realtime` 队列投递最多 1 个任务 `{"notification_id": "<uuid>"}`（批量/全部已读以本次实际归属本人的已读记录 ID 之一作为定位依据）。
- **积压控制**：WS 关闭（`WS_ENABLED=false`）、推送凭据缺失或 `consumer_fast` 关闭（`QUEUE_FAST_ENABLED=false`）时不入队；队列返回 `false` 或异常仅记 warning，不回滚业务写入。
- **消费**：`app/queue/redis/fast/NotificationRealtimeConsumer` 委托 `NotificationRealtimeService::consume()`：
  1. 严格校验 `notification_id` 必须是 36 位 UUID 字符串，忽略任何外部 `targets` / `user_id` 字段；非法形状或记录不存在静默丢弃。
  2. 查询 `notifications` 取得 `user_id`，经 `IdentityFacadeInterface::isUserActive()` 复核账号活跃（封禁 / 注销不推）。
  3. 调用 `RealtimePusher::pushToUser($userId, 'NOTIFICATION_SYNC_REQUIRED', [])` 向 `private-user-{user_id}` 推空载荷帧 `{type: "NOTIFICATION_SYNC_REQUIRED", ts, data: {}}`。推送异常仅记 warning。
- **客户端联调约定**：登录、回前台、重连成功或收到 `NOTIFICATION_SYNC_REQUIRED` 时重拉 `GET /v1/notifications/unread-count`，列表页可见时刷新第一页；合并高频信号，避免旧响应覆盖新结果；切换或退出账号清空本地通知缓存。

## 8. 测试与验证

- 迁移与约束：`tests/Feature/Notification/NotificationMigrationTest.php`（表结构、CHECK、唯一约束、列表/未读索引、零外键、回滚重放与 `EXPLAIN` 计划核验）。
- 互动事件、幂等与列表/已读 API：`tests/Feature/Notification/NotificationApiTest.php`（接收人矩阵、同账号不同分身自互动、并发点赞与重复监听幂等、事务回滚与写入异常隔离、拉黑/删除/暗隐藏/折叠/引用失效占位与恢复、本人注销 401 与互动方注销按 Can 现行可见性保留可跳转、越权与伪造游标、1 条 vs 20 条查询次数防 N+1、同时间戳跨页与并发已读快照）。
- 实时提醒：`tests/Feature/Notification/NotificationRealtimeTest.php`（真实 push 桩与队列、新增与已读投递、伪造 `targets` 防护、重复帧与关闭开关零积压、封禁/注销跳过、日志脱敏断言）。
- 容器装配契约：`tests/Unit/ContainerTest.php`（`CanNotificationFacadeInterface`、`NotificationService`、`NotificationRealtimeService` 单例与 `NotificationController` 每请求重建注入）。
