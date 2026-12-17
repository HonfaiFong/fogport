# 05 · Chat 模块设计：文字私聊、seq 可靠同步、单向亮真身与实时提醒

> 状态：已实现文字私聊（从罐头 / 评论发起）、seq 增量同步、已读水位、单向亮真身、
> 拉黑联动与实时提醒；M10 已实现未读汇总、本人置顶 / 归档与会话列表分区、
> 已读与偏好的自端多设备刷新、消息撤回（SYSTEM_RECALL 控制消息 + 原行脱敏；
> 写开关 `chat.recall_enabled` **上线前默认关闭**，见第 9 节上线前确认清单）。
> 闪聊撮合（FLASH_MATCH）、图片 / 语音消息（IMAGE 联调与已撤回图片拒绝续签待 M9
> 联合验收）、离线 Push 见「待实现」清单，规范随对应里程碑落地。

## 1. 范围

**已实现**

- `POST /v1/conversations/from-content`：从匿名罐头 / 评论发起私聊（不传目标用户 ID）
- `GET /v1/conversations`：会话列表（最近活动 keyset、未读数、按亮相状态脱敏的对端视图；可选 `folder=inbox|archive` 分区）
- `GET /v1/conversations/unread-count`：三类未读汇总（total / unread_conversations / archived_unread）
- `GET /v1/conversations/pinned`：本人置顶会话独立分页列表
- `PATCH /v1/conversations/{id}/preferences`：本人置顶 / 归档（每次一个布尔字段）
- `GET/POST /v1/conversations/{id}/messages`：seq 增量拉取与幂等发送（TEXT）
- `POST /v1/conversations/{id}/messages/{seq}/recall`：撤回本人图文消息（120 秒窗口；写开关 `chat.recall_enabled` 默认关闭，关闭时拒绝新撤回、读端不受影响）
- `POST /v1/conversations/{id}/read`：已读水位单调上报（实际推进后自端多设备刷新）
- `POST /v1/conversations/{id}/reveal`：本人单向亮真身（SYSTEM_REVEAL 系统消息）
- 拉黑联动：任一方向拉黑封闭会话并对双方隐藏，最后方向解除恢复原会话
- Safety CONVERSATION 载体解析器：拉黑后历史仍可举报，只落库待人工复核
- `chat-realtime` 队列：实时提醒与业务 Worker 隔离（consumer_fast 进程池消费）

**待实现（后续里程碑，勿虚报）**

| 事项 | 现状 |
| --- | --- |
| 闪聊（`POST /flash-match`，FLASH_MATCH 来源） | 待闪聊里程碑 |
| 图片 / 语音消息（IMAGE / VOICE 与 `media_items`） | 待媒体里程碑（M9）；IMAGE 已进入未读统计 / 撤回等白名单做前向兼容，实际写入端落地后联合验收，含已撤回图片拒绝续签 |
| 会话已关（CLOSED）独立于拉黑的业务状态 | 待决。历史 `status` 镜像列已删除（只服务过拉黑联动） |

## 2. 数据模型

迁移：

| 版本 | 类 | 作用 |
| --- | --- | --- |
| `20261206010000` | `CreateConversations` | 新建 `conversations` / `conversation_members` / `messages` |
| `20261218010000` | `AddChatMemberPreferencesAndRecall` | M10：成员 `pinned_at` / `archived_at` 与互斥 CHECK、置顶部分索引；消息 `recalled_at` / `recall_seq`、SYSTEM_RECALL 类型与幂等键语义精确化 |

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
| 授权真值 | 无本地状态列：拉黑 / 活跃判定一律在锁内直查 Safety PG 真值（`isMutuallyBlocked` / `isUserActive`）；历史 `status (ACTIVE/CLOSED_BY_BLOCK)` 镜像列已随迁移 `20261207010000` 删除 |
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
| `pinned_at` | 本人置顶时刻（可空 timestamptz；NULL = 未置顶）。只影响本人排序与分区，**绝不写** `conversations` 活动字段；重复置顶零写入不刷新排序 |
| `archived_at` | 本人归档时刻（可空 timestamptz；NULL = 未归档）。归档隐藏只作用于本人列表，对端不受影响 |

约束与索引：`ck_conversation_members_pin_archive_mutex`（置顶与归档互斥：归档自动清置顶，置顶自动解除归档，取消归档不恢复置顶）；
`idx_conversation_members_user_pinned (user_id, pinned_at DESC, conversation_id DESC) WHERE pinned_at IS NOT NULL`
（置顶列表 keyset 扫描的部分索引）。既有 `idx_conversation_members_user_conversation (user_id, conversation_id)` 保持不变。

`messages`：

| 列 | 说明 |
| --- | --- |
| `id` | 应用层 UUIDv7 |
| `conversation_id` + `sender_user_id` | **复合外键** → `conversation_members(conversation_id, user_id)`（同模块）：发送者必须是会话成员；该外键已间接约束会话存在，**不保留**指向 `conversations` 的重复直接外键 |
| `seq` | BIGINT，≥ 1（CHECK），`UNIQUE(conversation_id, seq)`；由用户对锁内联读的 `last_seq + 1` 分配（`appendMessage` 唯一写入口） |
| `msg_type` | `TEXT` / `IMAGE` / `VOICE` / `SYSTEM_REVEAL` / `SYSTEM_RECALL`（CHECK）；当前写入端仅 TEXT、SYSTEM_REVEAL 与 SYSTEM_RECALL，IMAGE 为 M9 前向兼容 |
| `body` | JSONB，CHECK `jsonb_typeof(body) = 'object'`；TEXT 为 `{text}`，SYSTEM_REVEAL 为 `{}`，SYSTEM_RECALL 为 `{target_seq}`；**撤回时原行 body 落库清空为 `{}`**（原文不在任何接口泄露；独立留证表待人工审核后台里程碑再评估） |
| `client_msg_id` | 幂等重放键；**客户端消息（TEXT / IMAGE / VOICE）必须非空、系统控制消息（SYSTEM_REVEAL / SYSTEM_RECALL）必须为 NULL（CHECK 精确语义）**；`UNIQUE(conversation_id, sender_user_id, client_msg_id)` 兜底幂等 |
| `recalled_at` / `recall_seq` | 撤回标记（成对可空：`ck_messages_recall_pair` 要求同时为 NULL 或同时非 NULL，且非空时 `recall_seq > seq`）；仅 TEXT / IMAGE 允许撤回（`ck_messages_recall_type`）；`recall_seq` 指向同会话 SYSTEM_RECALL 控制消息的 seq |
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
  （对端身份锁定在 can_participants，不会漂移）。新建与复用同样校验对端活跃（封禁 / 注销 → 404）；已建会话独立于来源后续隐藏 / 删除。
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
| `GET /conversations` | `?limit=`（默认 20，最大 50）、`?cursor=`、`?folder=`（可选 `inbox` / `archive`） | **200**：`{items, next_cursor}`（空页与游标尽头 `items: []`）。**不带 folder 保持旧契约**（全部可见会话、原顺序、原 `chat:{digest}` 游标域）；`folder=inbox` 只返回非归档且非置顶项（游标域 `chat:inbox:{digest}`）；`folder=archive` 只返回本人归档项（游标域 `chat:archive:{digest}`）；两个分区均按原 `(last_msg_at DESC, id DESC)` 排序。非法 folder 值、分区模式下的未知查询参数、跨域游标一律 400（旧模式保持既有参数兼容） |
| `GET /conversations/unread-count` | 无查询参数（任何未知参数 400） | **200**：`{total, unread_conversations, archived_unread}`——`archived_unread` 是 `total` 的子集；与逐会话 `unread_count` 共用同一套谓词语义（对方发送、本人水位后、TEXT / IMAGE、未撤回），排除双向拉黑；与 M6 通知未读完全独立 |
| `GET /conversations/pinned` | `?limit=`（默认 20，严格 1–50）、`?cursor=`（可选） | **200**：`{items, next_cursor}`——仅返回可见且本人 `pinned_at` 非空的会话，按 `(pinned_at DESC, conversation_id DESC)` keyset 分页，游标域 `chat:pinned:{digest}` |
| `PATCH /conversations/{id}/preferences` | `{pinned: bool}` 或 `{archived: bool}`（**每次仅一个字段**，严格布尔；空对象 / 双字段 / 非布尔 / 未知字段 400） | **200**：`{pinned, pinned_at, archived, archived_at}` 本人最终偏好状态。置顶清归档、归档清置顶；重复置顶 / 归档幂等零写入不刷新 `pinned_at` 排序；取消归档不恢复历史置顶；绝不写会话活动字段；仅在状态实际变化时仅推本人其他设备自端刷新（绝不向对端发送设置变更） |
| `GET /conversations/{id}/messages` | `?limit=`、`?after_seq=`、`?before_seq=`（增量与向前翻页**互斥**） | **200**：`{items: [{seq, msg_type, body, sender, created_at, recalled, recalled_at?, recall_seq?}], has_more, peer, me, last_seq, page}`——消息项统一带 `recalled` 布尔；已撤回原行 `recalled: true`、`recalled_at` / `recall_seq` 成对出站、`body` 恒为空对象（绝不泄露原文）；SYSTEM_RECALL 控制消息 `body` 只含 `{target_seq}`；`peer` 为当前对端白名单视图（**分页完成后重读双方可变成员字段**渲染，并发亮相落在消息页之后时同一响应的 SYSTEM_REVEAL 与 peer.mode 一致；PEER_REVEALED 帧无 ID / 身份时客户端凭它补拉识别新身份）；`me` 为本人当前身份与已读水位（`{mode, persona_id?, revealed, last_read_seq}`）；`last_seq` 为会话当前水位；`page: {first_seq, last_seq}` 是页首 / 页尾——朝 `before` 用页首、朝 `after` 用页尾继续分页，不跨过未返回的消息（空页为 `null`；只含控制消息的空白页同样按 `page.last_seq` 推进） |
| `POST /conversations/{id}/messages` | `{client_msg_id, msg_type: 'TEXT', body: {text}}`，嵌套字段白名单只允许 `text` | **201** 首发 / **200** 同 id 同正文重放（原 seq）；不同正文 409 `SEQ_CONFLICT`；**命中已撤回消息的旧 client_msg_id 重放统一 409 `SEQ_CONFLICT`（不返回原正文，禁止按新消息复活）**；响应即消息白名单视图 `{seq, msg_type, body, sender, created_at, recalled}`（对端视图 / 水位 / 分页位置一律由 GET 承担，POST 不做额外查询）；首次写入解除双方归档 |
| `POST /conversations/{id}/read` | `{last_read_seq: "N"}` | **200**：`{last_read_seq}` 实际水位；单调更新（不前进零写入、不触发提醒），未来水位 400；**实际推进后经自端同步任务仅通知本人其他设备（绝不通知对端泄露已读行为）** |
| `POST /conversations/{id}/reveal` | `{}` | **200**：`{revealed, revealed_at}` 实际状态；重复调用 200 不再写；首次亮相解除双方归档 |
| `POST /conversations/{id}/messages/{seq}/recall` | `{}`（仅空 JSON 对象）；`{seq}` 为十进制字符串（非法 400） | **200**：`{target_seq, recall_seq}`；重复撤回幂等返回同一结果（不推进 seq 不再提醒）；同会话 seq 不存在 404 `NOT_FOUND`；非本人消息或 SYSTEM_* 类型 409 `MESSAGE_RECALL_NOT_ALLOWED`；超过创建时间起 120 秒窗口 409 `MESSAGE_RECALL_EXPIRED`；**写开关关闭（`chat.recall_enabled=false`，上线前默认）时新撤回一律 409 `MESSAGE_RECALL_DISABLED`——成员资格与拉黑复核照常（404 契约不变），本人已成功撤回的重试幂等与历史占位 / 控制消息读端不受开关影响**；已读不影响撤回；撤回推进预览「撤回了一条消息」但**不清空双方归档** |

- 建聊响应与会话列表项同构：`{id, source_type, last_seq, last_msg_preview, last_msg_at,
  unread_count, peer, me: {mode, persona_id?, revealed, last_read_seq, pinned, archived}}`。
  `pinned` / `archived` 是本人偏好布尔态（M10 增量字段，向后兼容）；偏好时刻仅本人
  preferences 响应携带；对端视图（`peer`）绝不包含本人或对端的任何设置。
- 消息正文契约：1~2000 可见字符（保留换行、拒绝控制字符、敏感词初筛 400 `CONTENT_BLOCKED`）；
  `client_msg_id` 1~64 字符。非法会话 ID 在任何 PostgreSQL 查询前做形状校验，统一 404（杜绝 22P02 500）。
- 游标：`base64url(JSON{t, id, s})`，列表游标 `t` 为会话 `last_msg_at`、置顶列表游标 `t` 为本人
  `pinned_at`（UTC 微秒 ISO），`s` 绑定查询域 `chat[:inbox|:archive|:pinned]:{登录者 UUID 的
  sha256 摘要}`（base64 游标不携带明文 UUID），跨用户 / 跨分区（无 folder ↔ inbox ↔ archive ↔
  pinned 互传）/ 缺域复用一律 400。
- 未读数：本人水位之后对方发送的未撤回 TEXT / IMAGE 条数（`unreadMessages` 关联一次 withCount
  批量统计；SYSTEM_* 控制消息与已撤回消息一律不计——对方未读消息被撤回后角标立即减一）。
  汇总端点与逐会话计数共用同一谓词语义，单条聚合 SQL 一次算全量，禁止 `last_seq - last_read_seq`。
- 建聊限流 10 / 分钟、发送限流 60 / 分钟（`config/rate_limit.php`，键 `fogport:rl:sliding:chat.{scene}:user:{userId}`）；
  列表 / 未读 / 置顶 / 偏好 / 撤回复用通用读写路径，暂不单独限流。
- 自动解除归档：任一方新发有效消息（`POST /messages` 首次写入）或首次亮真身（`POST /reveal`
  首次写入）在原事务锁内清空**双方** `archived_at`（不影响任何一方 `pinned_at`）；幂等重放、
  重复亮相、已读上报、消息撤回均不解除归档。

## 5. 锁协议与事务边界（Chat ↔ Safety 共用）

同一真实用户对共用一把 PG 事务咨询锁（`SafetyFacadeInterface::lockUserPair()`，键
`user-pair:{较小 id}|{较大 id}`，与载体 pair_key 的来源域区分）。**建聊、发送、亮相、已读、
撤回、偏好设置、拉黑、解除拉黑**全部在各自事务体开头取锁，锁协议顺序：

1. `DbLock::advisoryXactLock(user-pair)` —— 与拉黑 / 解除拉黑互斥，串行同一用户对；
2. 发起方 `users` → `personas` 行锁（`assertAuthorAllowedForWrite`，与 Can 评论写路径同序，
   严防先拿父罐行锁再等用户行锁的交叉死锁）；撤回与偏好设置不锁用户行（撤回不校验发言资格——
   禁言用户仍可撤回本人既有合规消息，偏好整理不产生新发言）；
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
关系，轻量读 `last_seq` 裁决未来水位，条件更新推进单行。撤回在用户对锁内读取目标消息裁决
作者 / 类型 / 窗口 / 当前撤回状态：幂等重放零写入原样返回，首次撤回经 `appendMessage` 分配
控制 seq 写 SYSTEM_RECALL 并同事务 UPDATE 标记原行（`recalled_at` / `recall_seq` 成对、body
清空为 `{}`），写开关关闭时在成员与拉黑复核、目标与类型裁决之后拦下新撤回（404 / 409 身份
契约保持不变）；偏好设置在用户对锁内复核成员资格与拉黑后按当前状态条件更新成员行（状态迁移
收敛在单一 match：重复置顶 / 归档零写入不刷新排序，200 响应体由迁移结果直接给出，不提交后
重读成员行）。授权复核一律查 Safety PG 真值（`isMutuallyBlocked`，无派生镜像状态）；
任一方向拉黑的会话对双方隐藏，成员端点统一 404。

## 6. 拉黑授权（直查真值）

会话的拉黑授权（列表隐藏、成员端点 404、发送拒绝）由各写读路径在同一用户对锁内直查
Safety PG 真值，不派生镜像状态，也没有拉黑联动事件（历史 `safety.user_blocked` /
`safety.user_unblocked` 联动已随 `status` 镜像列删除而移除）。

Safety 侧 `blockUsersInternal` / `unblock` 先取用户对锁（unblock 先非锁定读取定位用户对
锁键，锁内单条带本人条件与 ID 的 Eloquent DELETE，影响行数为 0 按原口径 404），拉黑写入
靠复合主键唯一约束兜底 409；授权方在锁内读到的是已提交的当前关系。

## 7. Safety CONVERSATION 载体

`ConversationTargetResolver` 在组合根注册（无自动处置器，举报只落库待人工复核）：会话存在且
举报者是成员即解析出底层对端真实用户，`display_label` 固定「一条会话」（脱敏防反推）；
**不做拉黑过滤**——拉黑后历史仍可举报。非成员按「目标不存在」404，不区分原因。

## 8. 实时提醒（chat-realtime 队列）

- 投递：`DB::afterCommit()` 之后才 `Redis::send('chat-realtime', job)`（Webman redis-queue 插件连接，
  统一入口 `ChatRealtimeService::dispatch()`）；任务只携带内部标识——同步为
  `{event: CHAT_SYNC_REQUIRED, conversation_id}`，亮相为 `{event: PEER_REVEALED, conversation_id, actor_user_id}`，
  自端为 `{event: SELF_SYNC_REQUIRED, conversation_id, target_user_id}`，**绝不携带正文 / 序号 /
  身份资料 / 目标列表**；队列客户端返回 false 或投递异常只按失败告警，不影响已提交的 HTTP 结果。
- 积压控制：WS 关闭、推送凭据缺失或 consumer_fast 关闭（`QUEUE_FAST_ENABLED=false`，与
  `config/process.php` 同一开关）时**不投递**；投递失败只影响提醒，HTTP after_seq 仍可补齐。
- 消费：`app/queue/redis/fast/ChatRealtimeConsumer`（consumer_fast 进程池）→ `ChatRealtimeService`。
  消息形状守卫先于归一化（conversation_id / actor / target 必须是字符串，数组等非法类型静默丢弃；
  PEER_REVEALED 必须携带成员亮相者、SELF_SYNC_REQUIRED 必须携带目标本人 UUID）；
  消费时按会话的两个成员行现场裁决目标（**不接受任务自带目标**，伪造 targets 不能重定向），
  授权查现行 PG 拉黑关系（无派生镜像状态），亮相者必须是会话成员，自端目标必须是会话成员
  （目标只推本人，绝不向对端泄露已读行为或个人设置），回环调用前逐个复核账号资格；
  非法载荷与不存在会话静默丢弃，单目标推送失败只记 warning。
- 帧合约：`RealtimePusher::pushToUser(member, event, [])` → 私有频道 `private-user-{user_id}`，
  载荷 `{type, ts, data:{}}`。`CHAT_SYNC_REQUIRED` 推会话双方，`PEER_REVEALED` 只推对端，
  `SELF_SYNC_REQUIRED` 只推目标本人（已读水位实际推进、本人偏好实际变化、首次亮真身、
  以及本人归档被对端新活动自动解除时经由对应双方 / 自端帧覆盖）；客户端收到后统一经 HTTP `after_seq` / 会话接口补齐
  （既有失效订阅存在残余提示窗口，实时事件为尽力投递；GET 响应自带当前对端视图，帧无 ID 也能读到新身份）。
- 撤回离线同步：服务端提交后投递 `CHAT_SYNC_REQUIRED` 通知双方，客户端收到控制消息后按
  `conversation_id + target_seq` 幂等清除本地正文、缩略图与缓存；控制消息先到则保留撤回标记，
  避免旧分页响应把内容写回；即使页面只有控制消息也按 `page.last_seq` 推进。客户端离线期间按
  每个会话的 `last_seq` 差异补齐（不能只刷新第一屏），丢帧按原 HTTP 路径补齐。

## 9. 配置与错误码（`config/chat.php`）

限流项为 `config/rate_limit.php` 中的完整配置路径。

| 键 | 默认值 | 说明 |
| --- | --- | --- |
| `rate_limit.chat.create` | 10 / 60 秒 | 从内容发起私聊，按用户计数 |
| `rate_limit.chat.send` | 60 / 60 秒 | 发送消息，按用户计数 |
| `recall_window_seconds` | 120 | 撤回窗口（秒，自服务端创建时间起）。经 `MessageService::parseRecallWindowSeconds` 严格校验（仅正整数），非法配置在容器装配期即抛 `InvalidArgumentException` |
| `recall_enabled` | **false** | 撤回写开关。默认关闭：撤回与证据保留政策未定前不开放真实撤回写入（读端已就绪：历史占位与 SYSTEM_RECALL 控制消息始终可解析，本人已成功撤回的重试幂等不受开关影响）。经 `MessageService::parseRecallEnabled` 严格校验（仅布尔值），非法配置在容器装配期即失败。**开启前必须完成下方「上线前确认清单」** |

错误码（Chat 5xxxx）：`50001 CONVERSATION_NOT_FOUND`（404：非成员 / 已拉黑 / 不存在 / 对端不活跃）、
`50003 SEQ_CONFLICT`（409：client_msg_id 已被不同正文占用，或命中已撤回消息的旧键重放）、
`50006 CONVERSATION_IDENTITY_LOCKED`（409：重复建聊换初始身份）、
`50007 MESSAGE_RECALL_NOT_ALLOWED`（409：非本人消息或 SYSTEM_* 控制消息不可撤回）、
`50008 MESSAGE_RECALL_EXPIRED`（409：超过服务端创建时间起的撤回窗口）、
`50009 MESSAGE_RECALL_DISABLED`（409：撤回写开关关闭时拒绝新撤回；本人已撤回重试仍幂等 200）。
通用沿用 1xxxx；建聊目标不可发起 404 `NOT_FOUND`、撤回目标 seq 不存在 404 `NOT_FOUND`、
禁自聊 400 `INVALID_PARAM`、禁言 403、封禁 403 `ACCOUNT_BANNED`、分身无效 404 `PERSONA_NOT_FOUND`。

### 上线前确认清单（M10 撤回开放 `recall_enabled=true` 的前置待办，不擅自决定）

以下事项属产品 / 运营决策与联合验收，实现侧不代为拍板；任何一项未确认前开关保持默认关闭：

1. **原文留存政策**：当前撤回把原行 body 落库清空为 `{}`（原文不留存）。若举报 / 合规要求保留
   原文，须先定独立留证表与访问边界（人工审核后台里程碑评估），并配套定稿保留期限与删除规则。
2. **举报前后处理**：会话 / 消息举报仅落库待人工复核；撤回与举报证据保留、被举报消息是否允许
   撤回、撤回后既有举报单如何处置均未定稿。
3. **客户端兼容确认**：旧客户端必须能解析 `recalled` 增量字段与 `SYSTEM_RECALL` 控制消息
   （按 `conversation_id + target_seq` 幂等清除本地正文、按 `page.last_seq` 推进空白控制页）；
   客户端升级覆盖不达预期时保持开关关闭。
4. **M9 联合验收待办**：IMAGE 撤回链路（写入端、已撤回图片拒绝续签、物理删除按保留策略）
   随 M9 落地后联合验收，不随本开关提前开放。
5. **回退预案**：回退先关 `recall_enabled`（保留能解析控制消息的读端），已有撤回数据时禁止
   强行降级旧 CHECK（迁移 down 会因存量 SYSTEM_RECALL 整体失败并回滚）。

## 10. 测试

- 集成（真实 PostgreSQL + Redis，`IDENTITY_TEST_*` 门控）：`tests/Feature/Chat/`
  - `ChatMigrationTest`：三表迁移 / 约束（含 REAL 即亮相、客户端消息必带幂等键、body 对象）/ 索引 /
    复合外键唯一性 / 回滚重放（MIGRATION_HEAD 同步）
  - `ChatEnhancementMigrationTest`（M10）：成员偏好列 / 互斥 CHECK / 置顶部分索引、消息撤回列 /
    成对与类型 CHECK / SYSTEM_RECALL 类型白名单 / 幂等键精确语义、从 M8 头升级 / 回滚 / 重放、
    带真实撤回数据的降级被旧 CHECK 拒绝（整体回滚，结构数据完整）、
    以及真实多会话样本（含长历史高水位少未读与无关用户消息）下的未读汇总与置顶分页
    参数化 `EXPLAIN (ANALYZE, BUFFERS)`：置顶分页按部分索引序扫描且无额外 Sort、
    未读真实聚合恰好返回一行；扫描量 / 耗时属规模相关性能验收，CI 不设硬上界或耗时门槛
    （shared hit + read 为累计访问次数，无与物理页数挂钩的通用上界，不假设大样本必然切换索引），
    按需在独立隔离 PG 以大样本 `EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)` 一次性核实
  - `ChatUnreadTest`：三类未读数与逐会话求和一致、双向拉黑隐藏与解除恢复、对端注销历史照常计数、
    与 M6 通知计数独立、撤回后未读同步减一、已读单调不回退且仅推自端多设备、1 vs 20 会话查询次数恒定（无 N+1）
  - `ConversationPreferencesTest`：置顶 / 归档互斥与幂等（重复置顶不刷新顺序、归档清置顶、
    取消归档不恢复）、严格 JSON 参数校验、folder 分区与旧列表兼容、游标域完全隔离、拉黑与非成员 404、
    发送与首次亮相自动解除双方归档（重放 / 重复亮相 / 已读 / 撤回不解除）、设置变化仅推本人其他设备、
    多进程并发设置与发送竞争
  - `MessageRecallTest`：可控时钟（Carbon test API，零 `sleep()`）覆盖窗口内 / 恰好边界 / 超时、
    已读仍可撤回、他人消息与 SYSTEM_* 禁止撤回 409、重复撤回幂等不推进 seq 不重复推送、
    已撤回键重发 409 不泄露原文、撤回更新预览且不解除归档、after_seq / before_seq（含空白控制页）
    占位与 SYSTEM_RECALL、拉黑期间 404 与解除后占位仍在、禁言用户撤回本人消息、
    撤回写开关两态（关闭时新撤回 409 `MESSAGE_RECALL_DISABLED`，身份 / 关系 / 目标契约与
    已撤回重试幂等、读端保持不变）、撤回事务任一步注入失败整体回滚（控制行 / seq / 预览 /
    正文 / 撤回字段 / 队列零残留；注入早于 CHAT_SYNC_REQUIRED 的 afterCommit 注册，不声称
    验证已注册回调的回滚抑制）、开关助手严格保存 / 恢复契约（合法 true / false 原样保存，
    缺失或非 bool 初值明确失败且零改动）、
    多进程并发（双请求撤同一条、撤回与发送 / 亮相 / 拉黑竞争）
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
