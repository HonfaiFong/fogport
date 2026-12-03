# 05 · Chat 模块设计：文字私聊、seq 可靠同步、单向亮真身与实时提醒

> 状态：已实现文字私聊（从罐头 / 评论发起）、seq 增量同步、已读水位、单向亮真身、
> 拉黑联动与实时提醒队列。闪聊撮合（FLASH_MATCH）、图片 / 语音消息、站内通知与
> 离线 Push 见「待实现」清单，规范随对应里程碑落地。

## 1. 范围

**已实现**

- `POST /v1/conversations/from-content`：从匿名罐头 / 评论发起私聊（不传目标用户 ID）
- `GET /v1/conversations`：会话列表（最近活动 keyset、未读数、按亮相状态脱敏的对端视图）
- `GET/POST /v1/conversations/{id}/messages`：seq 增量拉取与幂等发送（TEXT）
- `POST /v1/conversations/{id}/read`：已读水位单调上报
- `POST /v1/conversations/{id}/reveal`：本人单向亮真身（SYSTEM_REVEAL 系统消息）
- 拉黑联动：任一方向拉黑封闭会话并对双方隐藏，最后方向解除恢复原会话
- Safety CONVERSATION 载体解析器：拉黑后历史仍可举报，只落库待人工复核
- `chat-realtime` 队列：实时提醒与业务 Worker 隔离（consumer_fast 进程池消费）

**待实现（后续里程碑，勿虚报）**

| 事项 | 现状 |
| --- | --- |
| 闪聊（`POST /flash-match`，FLASH_MATCH 来源） | 待闪聊里程碑 |
| 图片 / 语音消息（IMAGE / VOICE 与 `media_items`） | 待媒体里程碑 |
| 站内通知与离线 Push（`push-high` 队列与 Notification 模块） | 待 Notification 里程碑 |
| 会话已关（CLOSED）独立于拉黑的业务状态 | 当前 status 仅由拉黑联动维护 |

## 2. 数据模型

迁移：

| 版本 | 类 | 作用 |
| --- | --- | --- |
| `20261206010000` | `CreateConversations` | 新建 `conversations` / `conversation_members` / `messages` |

`conversations`：

| 列 | 说明 |
| --- | --- |
| `id` | 应用层 UUIDv7 |
| `source_type` | `CAN` / `COMMENT` / `FLASH_MATCH` / `PROFILE`（CHECK）；前两者本期实现，指向 Can 的**跨模块逻辑标识（零外键）** |
| `source_id` | 来源载体 ID（罐头或评论自身 ID，评论绝不落父罐 ID） |
| `pair_key` | 唯一（`uk_conversations_pair_key`）：`{source_type}:{source_id}:{较小 user_id}\|{较大 user_id}`——来源类型 + 来源 ID + 排序后的真实双方；不同来源独立，同来源同对用户幂等复用 |
| `last_seq` | BIGINT，从 0 开始，非负 CHECK；随消息写入单调推进（用户对锁内的联查读 + 会话 UPDATE 取写锁） |
| `last_msg_preview` | 末条可见内容的必要截断预览（TEXT 截 120 字符；SYSTEM_REVEAL 用固定文案「亮出了真身」） |
| `last_msg_at` | timestamptz；创建时刻即最近活动，随消息写入同事务推进 |
| `status` | `ACTIVE` / `CLOSED_BY_BLOCK`（CHECK）；只由拉黑联动监听器维护，**授权判定不依赖它**（一律查 Safety PG 真值） |
| `created_at` | timestamptz |

索引：无额外索引；列表按 `(last_msg_at DESC, id DESC)` keyset 排序，行数由成员域约束。

`conversation_members`：

| 列 | 说明 |
| --- | --- |
| PK `(conversation_id, user_id)` | 双人会话恰好两行；`conversation_id` 同模块外键指向 `conversations`（RESTRICT） |
| `initial_mode` | `REAL` / `PERSONA`（CHECK），发起方取自请求、对端取自 `can_participants`（单帖身份唯一来源），写入后不可变 |
| `persona_id` | 跨模块逻辑标识（零外键）；CHECK 互斥：REAL 必为 NULL，PERSONA 必填 |
| `identity_revealed` | REAL 成员创建即 true（**CHECK：REAL 不允许存成未亮相**）；PERSONA 初始 false，仅本人可不可逆亮相 |
| `revealed_at` | 亮相时刻（条件 UPDATE 成功时写入） |
| `last_read_seq` | BIGINT，非负 CHECK，默认 0；条件更新原子单调推进 |

索引：`idx_conversation_members_user_conversation (user_id, conversation_id)`（本人成员域定位、拉黑联动按人求交）。

`messages`：

| 列 | 说明 |
| --- | --- |
| `id` | 应用层 UUIDv7 |
| `conversation_id` + `sender_user_id` | **复合外键** → `conversation_members(conversation_id, user_id)`（同模块）：发送者必须是会话成员；该外键已间接约束会话存在，**不保留**指向 `conversations` 的重复直接外键 |
| `seq` | BIGINT，≥ 1（CHECK），`UNIQUE(conversation_id, seq)`；由用户对锁内联读的 `last_seq + 1` 分配（`appendMessage` 唯一写入口） |
| `msg_type` | `TEXT` / `IMAGE` / `VOICE` / `SYSTEM_REVEAL`（CHECK）；本期仅 TEXT 与 SYSTEM_REVEAL |
| `body` | JSONB，CHECK `jsonb_typeof(body) = 'object'`；TEXT 为 `{text}`，SYSTEM_REVEAL 为 `{}` |
| `client_msg_id` | 幂等重放键；**客户端消息（TEXT / IMAGE / VOICE）必须非空（CHECK）**，SYSTEM_REVEAL 为 NULL；`UNIQUE(conversation_id, sender_user_id, client_msg_id)` 兜底幂等 |
| `created_at` | timestamptz |

索引：`uk_messages_conversation_seq (conversation_id, seq)` 兼作消息翻页与增量拉取的扫描索引。

## 3. 身份与隐私

- **发起**：客户端只传 `{source_type, source_id, my_identity_mode, my_persona_id?}`，绝不传对方
  `user_id`。目标作者与对端初始身份由 `CanChatFacade` 反查（可见性复用 `CanService` 唯一实现）：
  CAN 按详情口径；COMMENT 要求评论 NORMAL 且父罐可见，成员身份查父罐参加者、来源返回评论自身 ID
  （同罐同作者两条评论是两个独立来源）。目标作者就是发起者 → 400 禁自聊；来源不可见（含拉黑
  作者、已删除 / 隐藏 / 折叠）统一 404，**不提供隐藏来源的复用回退**——已建会话的继续访问走
  列表与消息端点。
- **初始身份**：发起方用所选模式 / 分身（入口即经 `assertAuthorAllowedForWrite` 校验建聊资格，
  新建与复用同口径）；对端用其在 `can_participants` 的单帖身份。REAL 成员从创建起可见且无系统
  亮相消息；PERSONA 成员初始脱敏，仅本人可在本会话不可逆亮相。
- **重复建聊**：同来源同身份 → 复用（200）；发起方换初始身份 → 409 `CONVERSATION_IDENTITY_LOCKED`
  （对端身份锁定在 can_participants，不会漂移）。已建会话独立于来源后续隐藏 / 删除。
- **对端渲染**：经 `IdentityFacadeInterface::renderConversationPeersBatch()` 批量读 +
  `AuthorPresenter::renderConversationPeer` 白名单：未亮相同意只出 `mode/display_name/avatar_code/
  mood_tag`（分身对端 JSON 绝不含 user_id / persona_id / 跨场景标识）；亮相同意出真身白名单
  （`mode/user_id/display_name/avatar_url`）。软删分身保留历史资料；注销 / 缺失显示「已注销用户」。
  消息出站 sender 只以 `SELF` / `PEER` 标识。
- **软删分身与禁言**：软删分身保留历史渲染但不再用于新发言；禁言不能创建、发言或产生亮相系统
  消息（入口与写路径资格统一经 Identity Facade 复核）；封禁 / 注销目标停止新增通信（成员端点 404），
  历史按 Identity 占位渲染。

## 4. 接口

前缀 `/v1`，统一[响应格式](../../PROJECT_SPEC.md#71-统一响应格式)与[JSON 入参约定](00-conventions.md#http-json-入参)。全部需要登录态；会话与消息端点仅成员可用，非成员 / 已拉黑 / 不存在统一 404 `CONVERSATION_NOT_FOUND`（50001）。**seq 与已读水位线上一律用合法十进制字符串**，范围 PG BIGINT（`SeqInput` 收口，数组等非法类型 400）。

| 方法与路径 | 请求体 / 参数 | 成功 |
| --- | --- | --- |
| `POST /conversations/from-content` | `{source_type: CAN\|COMMENT, source_id: uuid, my_identity_mode, my_persona_id?}` | **201** 新建 / **200** 复用：会话白名单视图 |
| `GET /conversations` | `?limit=`（默认 20，最大 50）、`?cursor=` | **200**：`{items, next_cursor}`（空页与游标尽头 `items: []`） |
| `GET /conversations/{id}/messages` | `?limit=`、`?after_seq=`、`?before_seq=`（增量与向前翻页**互斥**） | **200**：`{items: [{seq, msg_type, body, sender, created_at}], has_more, peer, me, last_seq, page}`——`peer` 为当前对端白名单视图（**分页完成后重读双方可变成员字段**渲染，并发亮相落在消息页之后时同一响应的 SYSTEM_REVEAL 与 peer.mode 一致；PEER_REVEALED 帧无 ID / 身份时客户端凭它补拉识别新身份）；`me` 为本人当前身份与已读水位（`{mode, persona_id?, revealed, last_read_seq}`）；`last_seq` 为会话当前水位；`page: {first_seq, last_seq}` 是页首 / 页尾——朝 `before` 用页首、朝 `after` 用页尾继续分页，不跨过未返回的消息（空页为 `null`） |
| `POST /conversations/{id}/messages` | `{client_msg_id, msg_type: 'TEXT', body: {text}}`，嵌套字段白名单只允许 `text` | **201** 首发 / **200** 同 id 同正文重放（原 seq）；不同正文 409 `SEQ_CONFLICT`；响应即消息白名单视图 `{seq, msg_type, body, sender, created_at}`（对端视图 / 水位 / 分页位置一律由 GET 承担，POST 不做额外查询） |
| `POST /conversations/{id}/read` | `{last_read_seq: "N"}` | **200**：`{last_read_seq}` 实际水位；单调更新（不前进零写入），未来水位 400 |
| `POST /conversations/{id}/reveal` | `{}` | **200**：`{revealed, revealed_at}` 实际状态；重复调用 200 不再写 |

- 建聊响应与会话列表项同构：`{id, source_type, last_seq, last_msg_preview, last_msg_at,
  unread_count, peer, me: {mode, persona_id?, revealed, last_read_seq}}`。
- 消息正文契约：1~2000 可见字符（保留换行、拒绝控制字符、敏感词初筛 400 `CONTENT_BLOCKED`）；
  `client_msg_id` 1~64 字符。非法会话 ID 在任何 PostgreSQL 查询前做形状校验，统一 404（杜绝 22P02 500）。
- 游标：`base64url(JSON{t, id, s})`，`t` 为会话 `last_msg_at`（UTC 微秒 ISO），`s` 绑定查询域
  `chat:{登录者 UUID 的 sha256 摘要}`（base64 游标不携带明文 UUID），跨用户 / 缺域复用一律 400。
- 未读数：本人水位之后对方发送的 TEXT 数量（`unreadMessages` 关联一次 withCount 批量统计）。
- 建聊限流 10 / 分钟、发送限流 60 / 分钟（`config/chat.php`，键 `fogport:rl:sliding:chat:{scene}:user:{userId}`）。

## 5. 锁协议与事务边界（Chat ↔ Safety 共用）

同一真实用户对共用一把 PG 事务咨询锁（`SafetyFacadeInterface::lockUserPair()`，键
`user-pair:{较小 id}|{较大 id}`，与载体 pair_key 的来源域区分）。**建聊、发送、亮相、已读、
拉黑、解除拉黑**全部在各自事务体开头取锁，锁协议顺序：

1. `DbLock::advisoryXactLock(user-pair)` —— 与拉黑 / 解除拉黑互斥，串行同一用户对；
2. 发起方 `users` → `personas` 行锁（`assertAuthorAllowedForWrite`，与 Can 评论写路径同序，
   严防先拿父罐行锁再等用户行锁的交叉死锁）；
3. 按需锁 `cans`（`lockVisibleCan` 持锁复核来源）；`conversations` 不做独立持锁读——
   本人成员行联查一并取 `conversations.last_seq`，随后推进水位的会话 UPDATE 自身持有行锁；
4. 写 `conversation_members` / `messages` / 预览与 seq（`appendMessage` 为每会话唯一 seq 写入口）。

事务边界：敏感词初筛、预览截断、参数解析、预查询、资格预检在事务外；事务内只有必要的
原子写入与必须在锁内完成的授权 / 并发复核；渲染、Redis 投递、实时 HTTP 全部在事务提交后。
发送与亮相经同一 `appendMessage`（Eloquent UPDATE 推进 last_seq / 末条预览与时间 + 消息
INSERT，`last_msg_at` 按模型日期格式显式序列化保留微秒；任一步失败整体回滚）。亮相在用户对
锁内先按成员当前状态裁决重复（已亮相零写入直接返回），再按锁序锁本人用户行校验资格，最后
同一事务写 SYSTEM_REVEAL 与成员亮相状态——真实并发重复亮相恰好一条系统消息；发送按锁内
当前亮相状态裁决发言模式（已亮相以真身发言，未亮相以初始分身发言）；已读只需用户对锁保护
关系，轻量读 `last_seq` 裁决未来水位，条件更新推进单行。授权复核一律查 Safety PG 真值
（`isMutuallyBlocked`），不依赖可能滞后的 status 镜像；任一方向拉黑的会话对双方隐藏，
成员端点统一 404。

## 6. 拉黑联动（提交后事件）

| 事件 | Chat 监听 | 语义 |
| --- | --- | --- |
| `safety.user_blocked` | `SyncConversationStatusOnBlockRelation`（两事件同一处理器） | 短事务：用户对咨询锁 → 锁内读双向拉黑真值算出目标状态 → 一条条件 UPDATE（`whereIn` 本人成员域子查询 + `whereExists` 对端成员，库内双方约束，只翻状态不符的行）。交错 / 陈旧事件按当前真值收敛（旧 close 读真值与写状态被锁串行化，真实解除不会留下脏 CLOSED） |
| `safety.user_unblocked` | 同上 | 双向已无任何拉黑关系即目标 ACTIVE——最后一个方向解除才恢复原会话，双向先后解除天然支持；授权仍查 Safety PG 真值，不读 user_blocks 表 |

监听器每次事件现场经容器解析 Facade，失败只记 warning（事务外）不影响拉黑事务结果；单条
条件 UPDATE 保证状态迁移原子。Safety 侧 `blockUsersInternal` / `unblock` 同样先取用户对锁
（unblock 先非锁定读取定位用户对锁键，锁内单条带本人条件与 ID 的 Eloquent DELETE，影响行数
为 0 按原口径 404），拉黑写入靠复合主键唯一约束兜底 409。

## 7. Safety CONVERSATION 载体

`ConversationTargetResolver` 在组合根注册（无自动处置器，举报只落库待人工复核）：会话存在且
举报者是成员即解析出底层对端真实用户，`display_label` 固定「一条会话」（脱敏防反推）；
**不做拉黑过滤**——拉黑后历史仍可举报。非成员按「目标不存在」404，不区分原因。

## 8. 实时提醒（chat-realtime 队列）

- 投递：`DB::afterCommit()` 之后才 `Redis::send('chat-realtime', job)`（Webman redis-queue 插件连接）；
  任务只携带内部标识——同步为 `{event: CHAT_SYNC_REQUIRED, conversation_id}`，亮相为
  `{event: PEER_REVEALED, conversation_id, actor_user_id}`，**绝不携带正文 / 序号 / 身份 / 目标列表**；
  队列客户端返回 false 或投递异常只按失败告警，不影响已提交的 HTTP 结果。
- 积压控制：WS 关闭、推送凭据缺失或 consumer_fast 关闭（`QUEUE_FAST_ENABLED=false`，与
  `config/process.php` 同一开关）时**不投递**；投递失败只影响提醒，HTTP after_seq 仍可补齐。
- 消费：`app/queue/redis/fast/ChatRealtimeConsumer`（consumer_fast 进程池）→ `ChatRealtimeService`。
  消息形状守卫先于归一化（conversation_id / actor 必须是字符串，数组等非法类型静默丢弃）；
  消费时按会话的两个成员行现场裁决目标（**不接受任务自带目标**，伪造 targets 不能重定向），
  授权查现行 PG 拉黑关系（不依赖可能滞后的 status），亮相者必须是会话成员，回环调用前逐个
  复核账号资格；非法载荷与不存在会话静默丢弃，单目标推送失败只记 warning。
- 帧合约：`RealtimePusher::pushToUser(member, event, [])` → 私有频道 `private-user-{user_id}`，
  载荷 `{type, ts, data:{}}`。`CHAT_SYNC_REQUIRED` 推会话双方，`PEER_REVEALED` 只推对端；
  客户端收到后统一经 HTTP `after_seq` / 会话接口补齐（既有失效订阅存在残余提示窗口，
  实时事件为尽力投递；GET 响应自带当前对端视图，帧无 ID 也能读到新身份）。

## 9. 配置与错误码（`config/chat.php`）

| 键 | 默认值 | 说明 |
| --- | --- | --- |
| `rate_limit.create` | 10 / 60 秒 | 从内容发起私聊，按用户计数 |
| `rate_limit.send` | 60 / 60 秒 | 发送消息，按用户计数 |

错误码（Chat 5xxxx）：`50001 CONVERSATION_NOT_FOUND`（404：非成员 / 已拉黑 / 不存在 / 对端不活跃）、
`50003 SEQ_CONFLICT`（409：client_msg_id 已被不同正文占用）、`50006 CONVERSATION_IDENTITY_LOCKED`
（409：重复建聊换初始身份）。通用沿用 1xxxx；建聊目标不可发起 404 `NOT_FOUND`、禁自聊 400
`INVALID_PARAM`、禁言 403、封禁 403 `ACCOUNT_BANNED`、分身无效 404 `PERSONA_NOT_FOUND`。

## 10. 测试

- 集成（真实 PostgreSQL + Redis，`IDENTITY_TEST_*` 门控）：`tests/Feature/Chat/`
  - `ChatMigrationTest`：三表迁移 / 约束（含 REAL 即亮相、客户端消息必带幂等键、body 对象）/ 索引 /
    复合外键唯一性 / 回滚重放（MIGRATION_HEAD 同步）
  - `ChatApiTest`：目标解析（罐头 / 评论，同罐同作者双评论独立来源）、身份规则与幂等复用 409、
    禁自聊 400、统一 404（含拉黑 / PRIVATE / 注销 / 封禁对端 / 禁言）、列表（最近活动排序、未读数、
    last_seq、域绑定游标与摘要、空页 200 []）、来源隐藏后既有成员继续可访问而 from-content 按当前
    可见性裁决、非成员越权 404、禁言 / 软删分身 / 注销占位、限流 429
  - `ChatMessageApiTest`：seq 单调分配与幂等重放（同 id 同正文 200 原序号、异正文 409、幂等键按
    发送者隔离）、POST 只回原消息白名单、预览截断、GET 响应的对端视图 / 本人身份与水位 / last_seq /
    页首尾位置、对端设备凭 after_seq 补拉识别亮相前后 peer 白名单切换、默认最近一页升序、
    after_seq / before_seq 互斥与数组入参 400、非法会话 UUID 404、已读单调与实际水位、亮相状态机
    （SYSTEM_REVEAL / 不可逆 / 重复零写入 / 固定文案 / REAL 无操作）、嵌套 body 白名单、敏感词、
    发送限流、出站零泄露（未亮相分身对端 vs 已亮相真身对端）
  - `ChatBlockTest`：任一方向拉黑封闭并对双方隐藏（list / messages / send / read / reveal 全 404）、
    解除恢复、双向先后解除、陈旧事件不重新封闭、拉黑后 CONVERSATION 举报仍可提交且只落库、
    拉黑期间 from-content 404、生产组合根注册契约、用户对锁协议下 Safety 旧语义保持
  - `ChatConcurrencyTest`（proc_open 多进程独立 PG 连接真实并发）：并发建聊恰好一次创建其余复用、
    并发发送序号严格 1..N 无缺口、同 client_msg_id 恰好一条、同键异正文恰好一个 409、
    并发亮相（含拿锁前均读到旧状态）恰好一条 SYSTEM_REVEAL、建聊与评论同罐并发无死锁（锁序
    users → cans）、拉黑与发送两种确定提交顺序（锁屏障钉住先后：先发后拉消息保留会话转封闭、
    先拉后发 404 零写入）、双向并发解除恢复
  - `ChatRealtimeTest`（真实 push 内核桩 + 真实队列）：提交后入队、任务只含内部标识、消费帧
    `{type, ts, data:{}}` 到双方私有频道、亮相只推对端、消费者按成员行裁决且拒绝任意 targets /
    非成员亮相者、拉黑跳过（PG 真值）、资格复核、非法载荷静默丢弃、快速队列 / WS / 凭据关闭零积压
- 容器装配契约（`tests/Unit/ContainerTest.php`）：Chat 系服务单例与控制器构造注入。
