# 04 · Can 模块设计：情绪之海、文字罐头、评论共鸣、帖内匿名身份、随机捞罐、跨海发现流与评论定位

> 状态：已实现情绪海列表、文字罐头（发布 / 海列表 / 详情 / 作者删除）、帖内单身份、
> 评论与共鸣、个人中心本人内容列表（`/v1/me/cans`、`/v1/me/comments`、`/v1/me/likes`）、
> 随机捞罐与 Redis 候选池、跨海发现流（`/v1/discovery/cans`，配置白名单内两模式聚合）、
> 评论精准定位与双向翻页（`/comments/{commentId}/context`、`/comments/context-page`），
> 并向 Safety 注册 CAN / COMMENT 载体的真实解析与自动处置。
> 媒体直传见「待实现」清单，规范随对应里程碑落地。

## 1. 范围

**已实现**

- `GET /v1/seas`：情绪海列表（元数据 + 雷区预警文案）
- `POST /v1/cans`：发布文字罐头（真身 / 分身双轨、可见性、敏感词初筛、发布限流）
- `GET /v1/cans?sea_id=&limit=&cursor=`：按海从新到旧的 keyset 分页（可见性与双向拉黑库侧过滤）
- `GET /v1/cans/{canId}` / `DELETE /v1/cans/{canId}`：详情（可见性裁决）与作者软删除
- 帖内单身份：`can_participants`（PK (can_id, user_id)），`scoped_token` 同帖稳定、跨帖不同
- `POST/GET /v1/cans/{canId}/comments`：评论（首条身份锁定全帖、引用规则、折叠占位）
- `POST/DELETE /v1/cans/{canId}/like`：共鸣（幂等 204、计数原子增减、`liked_by_me` 批查）
- `GET /v1/me/cans`、`GET /v1/me/comments`、`GET /v1/me/likes`：个人中心跨海本人发布、本人评论与本人当前共鸣列表（只读、登录归属、库侧过滤与 keyset 倒序翻页）
- `POST /v1/cans/pick`：随机捞罐（Redis 候选池 + PG 权限复核 + Lua 认领去重）
- `GET /v1/discovery/cans`：跨海发现流（配置白名单海内 `latest` / `unanswered` 两模式聚合，只读不消耗捞罐名额）
- `GET /v1/cans/{canId}/comments/{commentId}/context`：评论精准定位（锚点前后各 `radius` 条，旧→新单页 + 双向游标）
- `GET /v1/cans/{canId}/comments/context-page`：定位上下文单侧翻页（`older` / `newer`，严格不含边界）
- Safety CAN / COMMENT 载体：真实解析器（复用可见性、固定脱敏标签）与处置器（暗隐藏 / 折叠）

**待实现（后续里程碑，勿虚报）**

| 事项 | 现状 |
| --- | --- |
| 媒体直传（`media_items`、`POST /media/presign`） | 待媒体里程碑（届时再迁移列） |

## 2. 数据模型

迁移：

| 版本 | 类 | 作用 |
| --- | --- | --- |
| `20261204010000` | `CreateSeas` | 新建 `seas` |
| `20261204020000` | `CreateCans` | 新建 `cans` |
| `20261204030000` | `CreateCanParticipants` | 新建 `can_participants` |
| `20261205010000` | `CreateComments` | 新建 `comments` |
| `20261205020000` | `CreateCanLikes` | 新建 `can_likes` |
| `20261209010000` | `CreateNotifications` | 新建 `notifications`（Notification 模块） |
| `20261210010000` | `AddPersonalCenterIndexes` | 为个人中心跨海倒序列表新增三张表的用户维度索引 |
| `20261217010000` | `AddDiscoveryPublicIndex` | 为跨海发现流新增部分索引 `idx_cans_discovery_public`（`cans (created_at DESC, id DESC) WHERE visibility = 'PUBLIC'`） |

板块集合与文案是产品决策数据：**迁移不播种正式海**，由部署时按产品配置写入；集成测试使用隔离 fixture 自建。新部署用 `php webman seas:seed` 初始化（幂等，只插入不覆盖：与既有 id/slug 冲突或字段不一致时整体报错退出）。默认种子 `database/seeds/dev_seas.php` 是带开发标识的本地样例（id 9001+、slug `dev-` 前缀）；生产把核准的运营配置另存为同结构 PHP 文件后 `--file=<路径>` 导入。

`seas`：

| 列 | 说明 |
| --- | --- |
| `id` | SMALLINT 正整数（`ck_seas_positive_id`），业务固定枚举主键，应用从不生成 |
| `slug` | 唯一（`uk_seas_slug`），路由 / 调试定位 |
| `name` / `warning_banner` | 板块名与顶部雷区预警文案（可空） |
| `allow_real_only` | true 时仅允许真身发言（对写入生效） |
| `sort_order` | 列表顺序（升序，同序按 id） |

`cans`：

| 列 | 说明 |
| --- | --- |
| `id` | 应用层 UUIDv7 |
| `sea_id` | SMALLINT；**同模块外键** `fk_cans_sea_id` → `seas`（RESTRICT） |
| `author_user_id` | 指向 Identity `users` 的跨模块逻辑标识，**零外键**；账号生命周期由 `identity.user_deleted` 事件驱动 |
| `content` | 正文（TEXT，1~2000 可见字符，保留换行，拒绝控制字符） |
| `visibility` | `PUBLIC` / `PRIVATE` / `SHADOW_HIDDEN` / `DELETED`（CHECK 约束）；DELETED 是作者软删除的状态迁移，行保留 |
| `allow_comment` | 默认 true |
| `show_guardian` | 默认 false，仅 REAL 身份可开启 |
| `reply_count` / `like_count` | 非负 CHECK（`ck_cans_counts_non_negative`），与实际增减同事务原子变更 |
| `created_at` / `updated_at` | timestamptz；`updated_at` 供捞罐池「近期变更」增量修复 |

索引：`idx_cans_sea_created (sea_id, created_at DESC, id DESC)`（海列表 keyset 翻页）；`idx_cans_author_created (author_user_id, created_at DESC, id DESC)`（个人中心「我发布的」keyset 翻页）；`idx_cans_discovery_public (created_at DESC, id DESC) WHERE visibility = 'PUBLIC'`（跨海发现流：多海 IN 聚合按序扫描命中 LIMIT 即止，隔离库 20 万行实测首屏 / 深页 / 高拉黑均 ≤5 buffers；零评论部分索引经同批实测暂不落地——`reply_count` 参与索引键会让每条评论的计数增量退化为非 HOT 更新，留作观察后的备选项）。

`can_participants`（帖内身份唯一来源）：

| 列 | 说明 |
| --- | --- |
| PK `(can_id, user_id)` | 同一用户在同一罐头下只有一条身份记录，首次发言写入 |
| `scoped_token` | `substr(hmac_sha256(SCOPED_TOKEN_SECRET, can_id:user_id), 0, 16)`，同帖稳定、跨帖不同；`(can_id, scoped_token)` 唯一（`uk_can_participants_scoped_token`）兜底哈希截断碰撞 |
| `identity_mode` | `REAL` / `PERSONA`（CHECK） |
| `persona_id` | 跨模块逻辑标识（零外键）；CHECK 互斥：REAL 必为 NULL，PERSONA 必填 |

**楼主不落列**：由 `(cans.author_user_id, can_participants.user_id)` 匹配推导，不存在可漂移的冗余标记。
`can_id` 同模块外键指向 `cans`（RESTRICT）。

`comments`：

| 列 | 说明 |
| --- | --- |
| `id` | 应用层 UUIDv7 |
| `can_id` + `author_user_id` | **复合外键** → `can_participants(can_id, user_id)`（同模块）：只允许本罐参加者发言，评论身份与帖同源，不在评论表冗余身份列 |
| `reply_to_id` | 可空；复合外键自引用 `comments(can_id, id)` 保证同罐，「同罐且当前用户可见 NORMAL」由应用层裁决 |
| `content` | 正文（1~500 可见字符，保留换行，拒绝控制字符，敏感词初筛） |
| `status` | `1` 正常 / `2` 折叠（众包处置）/ `3` 删除（CHECK 约束）；折叠与删除是状态迁移，行保留 |
| `created_at` | timestamptz |

索引：`idx_comments_can_created (can_id, created_at, id)`（单罐旧→新 keyset 翻页）；`idx_comments_author_created (author_user_id, created_at DESC, id DESC)`（个人中心「我的评论」新→旧 keyset 翻页）；
`reply_count` 语义 = 该罐 `status = NORMAL` 的评论数，评论 +1、折叠 -1 均与实际变化同事务原子维护。

`can_likes`：PK `(can_id, user_id)`（天然防重），`created_at`（微秒精度 `TIMESTAMPTZ`）；`can_id` 同模块外键指向 `cans`；索引 `idx_can_likes_user_created (user_id, created_at DESC, can_id DESC)`（个人中心「我的共鸣」按共鸣时间倒序 keyset 翻页）。
点赞不建帖内身份（不写 `can_participants`）；`like_count` 只在实际插入 / 删除行时原子增减。

## 3. 身份与可见性

- **双轨身份**：`identity_mode REAL` 直接以真身发言；`PERSONA` 必须携带本人有效（未删除）分身，
  经 `IdentityFacadeInterface::assertAuthorAllowedForWrite()` 在事务内锁用户行后校验封禁 / 禁言 / 分身归属
  （行锁顺序 users → personas → cans → can_participants）。
- **出海白名单**：罐头视图字段固定 `id, sea_id, content, visibility, allow_comment, reply_count, like_count, created_at, author`。
  `author` 经 `IdentityFacadeInterface::renderAuthorsBatch()` 批量白名单渲染：REAL 出 `mode/user_id/display_name/avatar_url/is_guardian`；
  PERSONA 出六字段 `mode/scoped_token/display_name/avatar_code/mood_tag/is_op`，**绝不携带真实 user_id 或 persona_id**。
  参加者身份记录缺失或模式非法时 **fail closed**（渲染直接抛异常），绝不降级为 REAL 把真实作者泄露到匿名位。
- **可见性**（`CanService::resolveVisibleCan()` 是唯一实现，详情与 Safety CAN 解析共用）：
  - `DELETED` 对所有人不存在；`PRIVATE` / `SHADOW_HIDDEN` 仅作者本人；`PUBLIC` 按双向拉黑过滤；
  - `SHADOW_HIDDEN` 对出站一律映射为 `PUBLIC`，不向任何人（含作者）泄露众包暗隐藏状态；
  - 不可见（含非法 UUID 形状）统一 404 `CAN_NOT_FOUND`，不区分原因（防枚举）。
- **列表过滤**：对端拉黑集合一次批量读（`SafetyFacadeInterface::getMutuallyBlockedUserIds()`）后
  在库侧 `whereNotIn(author_user_id, …)` 排除，再 keyset 分页取 `limit+1`——不存在「分页后过滤」的空缺页，
  游标行永远来自可见集合。
- **删除**：仅作者可删（幂等 204，重复删除静默成功）；置 `visibility = DELETED`，非作者一律 404。
- **帖内身份锁定（评论）**：首条评论写入 `can_participants` 锁定全帖身份；再次发言的模式 / 分身与首条不一致
  → 409 `CAN_IDENTITY_LOCKED`。罐头出站视图与评论出站的作者视图共用同一参加者身份（`scoped_token` 稳定）。
- **评论出站**：字段固定 `id, reply_to_id, content, status, created_at, author`。`FOLDED` 占位出站
  （`content` / `author` 为 null，行保留）；`DELETED` 从列表排除；引用目标不可见（已折叠 / 已删除 /
  作者被拉黑）时 `reply_to_id` 出站归 null。楼主评论的 `author.is_op` 由 `(cans.author_user_id)` 推导。
- **共鸣**：幂等 204；可见才可赞（楼主可赞自己的罐头）；`liked_by_me` 在罐头视图批量批查。

## 3.1 评论与共鸣的并发约定

- 发评单事务：Identity 锁用户校验 → 锁父罐行复核可见性 / 拉黑 / `allow_comment` / `allow_real_only` →
  校验引用与身份锁 → 写评论 → `reply_count +1`；敏感词初筛在事务前。
- 共鸣单事务：锁父罐行校验访问 → 实际插入 / 删除行时原子增减 `like_count`（重复点赞 / 取消幂等零计数）。
- Safety 处置事务内行锁顺序：父罐 → 评论（与发言写路径同序）。

## 4. 接口

前缀 `/v1`，统一[响应格式](../../PROJECT_SPEC.md#71-统一响应格式)与[JSON 入参约定](00-conventions.md#http-json-入参)。全部需要登录态。

| 方法与路径 | 请求体 / 参数 | 成功 |
| --- | --- | --- |
| `GET /seas` | 无 | **200**：`[{id, slug, name, warning_banner, allow_real_only, sort_order}]`（`sort_order` 升序） |
| `POST /cans` | `{sea_id, content, identity_mode, persona_id?, visibility?, allow_comment?, show_guardian?}` | **201**：罐头白名单视图 |
| `GET /cans` | `?sea_id=`（必填）、`?limit=`（默认 20，最大 50）、`?cursor=` | **200**：`{items: [罐头视图], next_cursor}` |
| `GET /cans/{canId}` | 无 | **200**：罐头白名单视图（含 `liked_by_me`） |
| `DELETE /cans/{canId}` | 无 | **204** |
| `POST /cans/{canId}/comments` | `{content, identity_mode, persona_id?, reply_to_id?}` | **201**：评论白名单视图 |
| `GET /cans/{canId}/comments` | `?limit=`（默认 20，最大 50）、`?cursor=` | **200**：`{items: [评论视图], next_cursor}`（旧→新） |
| `POST /cans/{canId}/like` | 无 | **204**（幂等） |
| `DELETE /cans/{canId}/like` | 无 | **204**（幂等） |
| `POST /cans/pick` | `{sea_id}` | **200**：`{item: 罐头视图\|null}`（候选耗尽 / 全被过滤时为 null） |
| `GET /me/cans` | `?limit=`（默认 20，整数 1–50）、`?cursor=` | **200**：`{items: [罐头视图], next_cursor}`（本人跨海，按 `cans.(created_at, id)` 倒序） |
| `GET /me/comments` | `?limit=`（默认 20，整数 1–50）、`?cursor=` | **200**：`{items: [{comment: 评论视图, can: {id, sea_id, content_preview}}], next_cursor}`（本人跨海，按 `comments.(created_at, id)` 倒序） |
| `GET /me/likes` | `?limit=`（默认 20，整数 1–50）、`?cursor=` | **200**：`{items: [{liked_at, can: 罐头视图}], next_cursor}`（本人当前共鸣，按 `can_likes.(created_at, can_id)` 倒序） |
| `GET /discovery/cans` | `?mode=`（必填 `latest`/`unanswered`）、`?sea_id=`（可选 SMALLINT 正整数）、`?limit=`（默认 20，整数 1–50）、`?cursor=` | **200**：`{items: [罐头视图], next_cursor}`（跨海聚合，详见 4.2） |
| `GET /cans/{canId}/comments/{commentId}/context` | `?radius=`（默认 10，整数 1–20） | **200**：`{items, anchor_id, older_cursor, newer_cursor}`（详见 4.3） |
| `GET /cans/{canId}/comments/context-page` | `?direction=`（必填 `older`/`newer`）、`?cursor=`（必填）、`?limit=`（默认 20，整数 1–50） | **200**：`{items, next_cursor}`（单侧继续，详见 4.3） |

- 发布入参：`sea_id` 严格整数且在 SMALLINT 范围（1~32767）；`content` 1~2000 可见字符（保留换行、拒绝控制字符、
  敏感词初筛 400 `CONTENT_BLOCKED`）；`identity_mode` `REAL|PERSONA`；`persona_id` PERSONA 时条件必填
  （本人有效分身，404 `PERSONA_NOT_FOUND`）；`visibility` 只接受 `PUBLIC`（默认）/`PRIVATE`；
  `allow_comment` 默认 true；`show_guardian` 默认 false、仅 REAL 可开启；`allow_real_only` 海发分身 400。
- 评论入参：`content` 1~500 可见字符；`reply_to_id` 必须同罐且当前用户可见 NORMAL，否则 404 `COMMENT_NOT_FOUND`；
  已关评论（`allow_comment = false`）对所有人 403 `COMMENT_NOT_ALLOWED`；身份锁冲突 409 `CAN_IDENTITY_LOCKED`。
- 错误口径：非法 / 越界参数 400 `INVALID_PARAM`；不存在的海 404；罐头不可见统一 404 `CAN_NOT_FOUND`；
  禁言 403（账号已被禁言）、封禁 403 `ACCOUNT_BANNED`；发布 / 评论 / 共鸣限流 429。
- 游标：`base64url(JSON{t, id, s?})`，`t` 为游标行 `created_at`（解码后统一换算 UTC 微秒传 SQL）、
  `s` 为可选查询域绑定。两种合约：Can 列表 / 评论 / 个人中心 / 发现流 / 上下文翻页严格域绑定（海列表绑海 ID、单罐评论绑 `can:{canId}`、
  个人中心分别绑 `me:cans:{sha256(viewerId)前16位}` / `me:comments:{摘要}` / `me:likes:{摘要}`、发现流绑 `discovery:{mode}:{sea:{seaId}|all}:{摘要}`、
  上下文翻页绑 `can-context:{canId}:{direction}:{摘要}`，均不携带明文账号，缺域 / 跨域 / 跨账号 / 跨模式 / 跨方向复用一律 400）；
  Safety `/blocks` 维持既有 t/id 游标合约（历史游标兼容，不引入域绑定）。
  形状 / 真实日历日期（2 月 31 日这类被 PHP 归一化的假日期） / ISO 偏移合法性
  （|偏移| ≤ 14:00，PHP 接受 ±23:59 而 PG 拒绝） / 换算后 UTC 年份 ≥ 1
  （PHP 接受 year 0 而 PG 报 out of range；0001-01-01 带正偏移逆推也会落回 UTC 年 0）校验，错误输入一律 400。

### 4.1 个人中心本人内容列表（`/v1/me/cans`、`/v1/me/comments`、`/v1/me/likes`）

由 Can 模块在 `app/Modules/Can/routes.php` 独立注册 `/v1/me` 路由组并显式挂载 `AuthMiddleware`（不增加 `Identity → Can` 反向依赖），与 Identity 的 `/v1/me`、`/v1/me/identities` 互不干扰。

- **归属与参数边界**：始终从 `requireIdentity()` 读取当前登录账号，拒绝任意未声明查询参数（`user_id`、`author_user_id`、`persona_id`、`sea_id`、排序字段等一律 400 `INVALID_PARAM`）。仅接受 `limit`（默认 20，严格整数且必须在 1–50，越界 400）与 `cursor`（空串按缺省处理，非字符串 / 损坏 / 跨域 / 跨账号一律 400）。空列表返回 200 `{"items":[],"next_cursor":null}`，不返回总数。
- **跨真身 / 分身合并与隔离**：三条列表按登录账号合并展示；每条记录严格按发言时在对应罐头绑定的 `can_participants` 批量渲染（`scoped_token` 跨罐隔离，分身位绝不输出 `user_id` / `persona_id`；分身更名即时生效、软删除后保留原资料、注销用户按「已注销用户」展示；缺失身份绑定 fail closed）。
- **`GET /v1/me/cans`**：本人全部非 `DELETED` 罐头（含 `PUBLIC`、`PRIVATE`、`SHADOW_HIDDEN`）；`PRIVATE` 显示 `PRIVATE`，`SHADOW_HIDDEN` 出站映射为 `PUBLIC`。删罐沿用 `DELETE /v1/cans/{canId}`，不物理级联清空历史互动。
- **`GET /v1/me/comments`**：本人全部非 `DELETED` 评论（每条评论/回复一项，含给自己写的评论，同罐多条不合并）；在数据库分页前按可见父罐（`Can::scopeVisibleTo` + 双向拉黑作者库侧排除）过滤，父罐不可见时整项排除。本人折叠评论保留占位（`status = 2`、`content = null`、`author = null`）；父罐仍可见但被引用目标已删除 / 折叠 / 作者被双向拉黑时仅将 `reply_to_id` 置 `null`。`can` 摘要仅返回 `{id, sea_id, content_preview}`（正文前 80 个 Unicode 字符，不拼 HTML，不带父罐作者）。
- **`GET /v1/me/likes`**：仅返回 `can_likes` 当前有效行（含自赞），按 `(can_likes.created_at DESC, can_likes.can_id DESC)` 倒序分页，并在数据库分页前过滤不可见与双向拉黑父罐；每项返回 `{liked_at, can}`（`liked_at` 与 `can.created_at` 独立返回，`liked_by_me` 以本次命中的共鸣行集合渲染，不写死为 `true`）。取消共鸣沿用 `DELETE /v1/cans/{canId}/like`（父罐不可见仍 404）；取消后从列表消失，再次共鸣按新时间置顶，同时 M6 历史共鸣通知保持原有去重语义与已读状态。
- **只读与客户端联调**：三条列表纯只读，不修改捞罐池、`seen`、通知未读数或互动计数；点击评论经 M8 评论精准定位接口直达目标楼层（`GET /cans/{canId}/comments/{commentId}/context`，见 4.3），M6 通知 `target` 同样可直达；详情访问仍实时鉴权（权限变更时 404 并刷新）；账号切换时客户端须清空本地列表与游标并丢弃旧响应。

### 4.2 跨海发现流（`GET /v1/discovery/cans`）

由 `DiscoveryController` / `DiscoveryService` 承载，挂 `AuthMiddleware`，纯只读（不改 `seen`、捞罐池分值、评论计数或通知已读状态，渲染批查 `can_likes` 只读）。严格查询参数白名单：`mode`（必填 `latest`/`unanswered`）、`sea_id`（可选 SMALLINT 正整数）、`limit`（默认 20，1–50）、`cursor`；未知参数 / 非法取值一律 400 `INVALID_PARAM`。

- **聚合范围（配置白名单）**：仅聚合 `config('can.discovery.allowed_sea_ids')` 白名单内、现存且 `warning_banner` 为空的海（服务层强制排除预警海——即使运营误配置也不会跨海露出，预警海仍可从海目录进入）。空白名单不聚合：不带 `sea_id` 返回 200 空页（入口由客户端按配置隐藏），绝不默认开放全部海。传 `sea_id` 时未知 / 不在白名单 / 预警海统一 404，不区分原因（防枚举）。白名单是运营配置的产品决策值，固化在 `config/can.php`，不走 `.env`；游标不当作鉴权，白名单变化后按当前生效集合过滤。
- **集合与排序**：`latest` = 生效海集合内他人的 `PUBLIC` 罐头，按 `(created_at DESC, id DESC)`，允许关评罐；`unanswered` = `latest` 集合中进一步满足 `allow_comment = true` 且 `reply_count = 0`（`reply_count` 统计 NORMAL 评论、含作者自评、折叠后可能重新归零，收到首条 NORMAL 评论即退出，无热度加权、无时间截断）。入口文案建议「暂无评论」，不承诺无人回应。
- **可见性过滤（不复用 `scopeVisibleTo`）**：聚合流显式库侧过滤 `visibility = 'PUBLIC'`、`author_user_id <> 当前登录人`（统一排除本人全部罐头——含本人公开，防止借发现流可见性差异推断本人暗隐藏处置状态；作者自查走 M7）、`sea_id IN (生效集合)` 与双向拉黑对端（`SafetyFacadeInterface::getMutuallyBlockedUserIds()` 一次批量读后 `whereNotIn`）。全部过滤在 `limit + 1` 分页之前完成，连续不可见记录不产生假空页。
- **游标**：复用 `KeysetCursor`（UTC 微秒 + UUID），查询域 `discovery:{mode}:{sea:{seaId}|all}:{sha256(viewerId) 前 16 位}`；跨模式 / 跨海范围 / 跨账号 / 跨接口复用与损坏游标一律 400。空页返回 200 `{"items":[],"next_cursor":null}`。响应项为 `CanPresenter` 白名单视图（`SHADOW_HIDDEN` 不会出现——非作者不可见，作者被本人排除规则排除）。

### 4.3 评论精准定位与双向翻页（`/comments/{commentId}/context`、`/comments/context-page`）

由 `CommentController` / `CommentService` 扩展，复用父罐可见性唯一实现（`CanService::resolveVisibleCan`）、`CommentPresenter`（整页批量渲染作者与引用，零 N+1）与既有 `idx_comments_can_created` 索引。两条路径均严格查询参数白名单；不改变原 `GET /comments` 的响应结构与行为，禁止 `OFFSET` 或循环调用旧接口。

- **定位（`GET /cans/{canId}/comments/{commentId}/context?radius=`）**：`radius` 默认 10、范围 1–20。先按现有规则鉴权父罐（不可见 404 `CAN_NOT_FOUND`），再查同罐且可见的锚点评论：错误罐、跨罐伪造、已删除、已折叠、作者被双向拉黑、形状非法的锚点统一 404 `COMMENT_NOT_FOUND`，不泄露隐藏原因（客户端可重新请求原罐详情）。锚点前后各按 `(created_at, id)` 严格比较取 `radius + 1` 条（较旧侧倒排取数后反转，较新侧正排），去掉探测行后合并为旧→新列表且锚点只出现一次（整页至多 `2×radius + 1` 条）；周边评论遵循评论列表同一规则（折叠占位、删除与拉黑过滤、引用失效出站归 null）。响应 `{items, anchor_id, older_cursor, newer_cursor}`：无更多时对应游标为 `null`；有更多时游标取当前页可见边界项（向前用最老可见项、向后用最新可见项，严格不包含边界，探测行由下一页重新取回，无缺口无重复）。
- **单侧翻页（`GET /cans/{canId}/comments/context-page?direction=&cursor=&limit=`）**：`direction` 必填 `older`/`newer`，`cursor` 必填，`limit` 默认 20、范围 1–50。沿请求方向严格不包含边界继续；**返回项一律旧→新排列**（`older` 侧服务端倒排取数后反转），与上下文顺序一致，前端可直接顺序拼接、无重复遗漏。`next_cursor` 取本页可见边界项（`older` 用最旧项、`newer` 用最新项），无更多时为 `null`。
- **上下文游标域**：独立绑定本人摘要、`can_id` 与方向（`can-context:{canId}:{direction}:{sha256(viewerId) 前 16 位}`）——原单罐评论游标（`can:{canId}`）、跨方向、跨罐、跨账号、损坏 / 缺域游标一律 400；同账号同方向复用合法。
- **定位入口与只读**：M6 通知 `target` 与 M7 我的评论 `comment.id + can.id` 均可直达定位；两条路径纯只读，一次定位的 SQL 次数不随评论所在页深增长（keyset 严格比较定位）。锚点在点击前失效（删除 / 折叠 / 拉黑）时统一 404 并由客户端回退原罐详情。

## 5. Safety 联动（CAN / COMMENT 载体）

- `TargetRegistry` 为装配期固定映射（无运行期注册入口）：CAN / COMMENT 解析器与处置器在组合根
  `config/container.php` 以惰性闭包注入 `CanService` / `SafetyFacadeInterface`，装配期不实例化，
  避免 Safety ↔ Can 构造环。
- 解析复用 `resolveVisibleCan()` 与评论可见性口径：举报 / 穿透拉黑不可见目标（PRIVATE、已删除、折叠、
  拉黑作者）统一 404，与详情 / 列表完全同口径；`display_label` 固定「一条罐头」/「一条评论」（脱敏）。
- 处置器在原举报事务内以带前置条件的原子更新执行状态迁移：CAN `PUBLIC → SHADOW_HIDDEN`、
  COMMENT `NORMAL → FOLDED`（先锁父罐再动评论，折叠时同事务原子递减 `reply_count`）；
  目标状态不符时返回 null，举报保留有效状态等待人工复核。
- `CONVERSATION` 载体解析器已由 Chat 模块在组合根注册（会话存在且举报者是成员即解析出底层
  对端，不做拉黑过滤——拉黑后历史仍可举报；无自动处置器，见 [Chat](05-chat.md#7-safety-conversation-载体)）。

## 6. 配置与限流（`config/can.php`）

限流项为 `config/rate_limit.php` 中的完整配置路径。

| 键 | 默认值 | 说明 |
| --- | --- | --- |
| `rate_limit.can.can` | 10 / 60 秒 | 发布罐头，按用户计数（键 `fogport:rl:sliding:can.can:user:{userId}`） |
| `rate_limit.can.comment` | 30 / 60 秒 | 发表评论，按用户计数 |
| `rate_limit.can.like` | 60 / 60 秒 | 点赞 / 取消共鸣，按用户计数 |
| `rate_limit.can.pick` | 30 / 60 秒 | 随机捞罐，按用户计数 |
| `pool.candidate_batch` | 200 | 每批从池中按分数取出的候选上限 |
| `pool.candidate_batches` | 3 | 捞取最多推进的批数（总扫描上限 = 200×3 = 600；常见命中只读第一批） |
| `pool.keep_top` | 5000 | Crontab 每海修剪保留的最高分数量 |
| `pool.seen_ttl_seconds` | 604800 | 已捞集合 TTL（7 天），只有实际认领新罐时续期 |
| `pool.restore_window_minutes` | 120 | 每小时修剪后按 `updated_at` 恢复近期变更投影的窗口 |
| `pool.rebuild_chunk` | 500 | 按海重建命令的分批大小 |
| `discovery.allowed_sea_ids` | `[]` | 跨海发现流白名单：仅聚合列出的现存海（服务层强制排除带 `warning_banner` 的海；空数组 = 不聚合，发现流为空页）。运营配置的产品决策值，调整直接改 `config/can.php`，不走 `.env` |

`SCOPED_TOKEN_SECRET`（`.env`，≥ 32 字节）供 `HmacSigner::scopedToken()` 使用，更换会使既有单帖标识失去稳定匹配。

## 6.1 随机捞罐与 Redis 候选池

**键空间**：`fogport:sea:pool:{sea_id}`（ZSET，Member = can_id，Score = 动态权重）；`fogport:user:seen:{user_id}`（Set，TTL 7 天，只在实际认领新罐时续期）。

**评分（反马太）**：`score = created Unix 秒 + (reply_count = 0 ? 14400 : -min(1800 × reply_count, 21600))`——零回复罐头享 4 小时红利；收到回复后每条回复衰减 30 分钟，最多衰减 6 小时，主动把曝光让给新罐头。

**投影（写路径，所有者：HTTP Worker 事务 / 处置监听器）**：每海只收公开罐头。发布 / 作者删除 / 评论计数变化在 `DB::afterCommit()` 之后按 PG 当前状态重投影（公开 → ZADD 当前分，其余 → ZREM）；`safety.content_auto_moderated` 提交后监听器处理 CAN 暗隐藏（出池）与 COMMENT 折叠（重算父罐投影）。投影失败只记 warning（可观测），绝不把 PG 事务误报为失败；池内成员可能短暂滞后，由捞取时的 PG 复核兜底。

**捞取（读路径，所有者：HTTP Worker）**：按分数从池顶分批推进——第 $b$ 批固定读取偏移 $[b \times 200, (b+1) \times 200 - 1]$，最多 `candidate_batches`（3）批（总扫描上限 `3 × 200 = 600`），两个预算（批数与扫描位置上限 600）由循环结构硬性约束，短批返回或池中途增长都不放大范围；常见命中只读第一批。批内乱序取样 → **PG 批量复核**（海 / 公开 / 非本人 / 双向拉黑——候选从 Redis 出，权限一律 PG；拉黑对端本次请求只查一次）→ 批内剩余候选循环经单次 Lua 脚本顺序 `SADD` 首个未捞 ID 并续期 7 天（Redis 脚本原子执行：**同一用户**的并发捞取最多认领一次同一候选，劣质候选不会写进 seen）→ **认领后重读 PG 实况并复核该作者双向拉黑**（`sea_id` / `visibility` / 非本人 / `isMutuallyBlocked`）→ 命中则返回罐头白名单视图。若认领后的候选已失效或命中双向拉黑竞态：保留既有 `seen` 认领语义、**不因单用户拉黑删除公共候选池成员**，并继续尝试该批剩余候选；只有本批全部剩余候选耗尽或全被认领失效后，若池尾已在本窗口内即确认耗尽，否则推进下一批。批数预算耗尽或池真实耗尽返回 null。范围随打分变化允许偏移漂移，不持久化翻页状态，也不扩大权限承诺。

**成本上界与实测（区分来源）**：
- 源码上界（由循环结构决定，候选阶段）：无批内竞态失效时每批 1 次批量复核 + 至多 1 次认领重读（总计 PG 查询 ≤ `2 + 2B` = 8，Redis 往返 ≤ `2B`）；发生认领后竞态失效时在同一批剩余合法候选中顺延尝试，总读取候选仍不超过 `3 × 200 = 600`。命中出站的渲染阶段（`CanPresenter`）单条结果最多再加 3 次 PG 查询（参加者批量、共鸣状态、作者批量）。
- 实测（独立收集的查询日志，隔离测试库；口径：**只统计 `CanPool::pick` 一次调用的 PG 查询**，不含 HTTP 鉴权 / 限流）：**8 次** = 海存在 1 + 拉黑并集 1 + 批量复核 3（首批全被拉黑过滤 → 次批复核 + 命中罐认领重读，`cans` 共 3 条）+ 出站渲染 3（`can_participants` / `can_likes` / `users` 批量各 1）。逐条核对，未提出新索引。

**故障语义**：候选耗尽 / 全被 PG 过滤 / 批数预算耗尽 → `200 {item: null}`（不是错误）；Redis 命令级错误显式区分——`zRevRange` 返回 `false`（空池返回空数组，二者不相等）与认领脚本返回 `false`（耗尽返回空串，二者不相等）都抛 `RuntimeException`，由全局异常处理器输出统一信封（500 `INTERNAL_ERROR`），绝不把驱动错误误报为空结果；错误消息只含操作语义，不带服务地址 / 凭据 / 业务原文。重建命令仅靠显式脚本状态或整数回执裁决：换入脚本返回 `'SWAPPED'` 确认换入（仅此时进入修复段）、返回 `'NOT_SWAPPED'` 确认前置拒绝并保留旧池；空海直接 `DEL` 只有返回非负整数（含 `0`）才确认成功；在换入 `EVAL` 或空海 `DEL` 变更命令边界遇异常、`false` 或未知回执一律归为结果未确认并抛出（不做错误文本分类，不保证旧池状态），日志与 CLI 不输出服务端错误原文。

**维护（所有者：Crontab 进程 / 运维命令）**：
- Crontab 每小时 `pruneAndRestore()` / `pruneAndRestoreWithSummary()`：**逐海先恢复再修剪，按海隔离失败**——每海先按 `updated_at` 恢复默认 **120 分钟**恢复窗口（`pool.restore_window_minutes`）内变更罐头的投影（公开 → ZADD 当前分，非公开 → 清残留），再按分数修剪只保留最高 `keep_top`（5000）。顺序保证最终修剪成功时池收敛至 `keep_top` 上限；单海失败只把 `sea_id`、阶段（`restore` / `prune` / `prepare`）与脱敏异常类别写入 `failures` 汇总（不重复输出 per-sea 异常日志，也不落连接异常原文），不阻断其余情绪海，由 Crontab 按汇总单次记录成功（`info`）、部分失败（`warning`）、失败（`error`）。**无无条件自愈承诺**：仅 120 分钟窗口内的近期变更可在后续周期重试恢复，超窗变更或丢池必须人工执行 `php webman can:rebuild-pool [--sea=ID]` 重建。
- **超窗与丢池恢复**：每小时恢复只覆盖默认 **120 分钟**内的 `updated_at` 变更；对于超过 120 分钟恢复窗口的历史变更或候选池丢失场景，必须执行 `php webman can:rebuild-pool [--sea=ID]` 从 PostgreSQL 重跑恢复。
- 按海分批重建入口（幂等可重跑）：`php webman can:rebuild-pool [--sea=ID] [--chunk=500]`（`chunk` 校验 1~5000、`sea` 必须存在）。流程：分批经 `WRITE_TEMP_SCRIPT` 累积到独立临时键（`sea:pool:{id}:rebuild:{rand}`；同一 Lua 脚本先用 Redis 7 `redis.acl_check_cmd` 预检 `EXPIRE` / `ZADD` 权限后再写并续 1 小时 TTL，内部按 500 条分片避开 Lua 5.1 `unpack` 栈上限；**批间修剪**使构建期峰值受 `keep_top + 批大小` 约束）→ 临时键修剪容量上限 → **单次 Lua 原子换入**（先 `pcall TYPE` 校验 `zset` 且 `ZCARD >= 1`，再用单源 `ZUNIONSTORE` 将已裁剪临时池复制到 live：Redis `*STORE` 自动清除 live TTL 使其 `TTL = -1`，同时临时源全程保留有限 TTL；换入成功后尽力 `DEL` 清理临时键并返回 `'SWAPPED'`；`TYPE` 不符或 `ZUNIONSTORE` 被拒时返回 `'NOT_SWAPPED'`，live 未动且临时键保持有限 TTL）→ 换入后按重建起点 `resyncRecent` 收敛并发写 → 收敛后再修剪（最终修剪成功时收敛至 `keep_top`；若换入后 `resyncRecent` 或最终修剪失败则记 warning，120 分钟窗口内可由定时维护重试，超窗或超限重跑重建）。空海直接 `DEL` 沿用统一回执契约：非负整数（含 `0`）确认成功并走 `resyncRecent` 补回并发发布，命令边界异常 / `false` / 未知回执归为结果未确认。
- 三类结果语义（代码 / CLI / 文档一致）：
  - **已知换入前失败（旧池保留）**：扫描、临时键写入/修剪（含 `WRITE_TEMP_SCRIPT` 拒绝）、或换入脚本显式返回 `'NOT_SWAPPED'` → live 键未被触碰，**旧池保留**原样，应用抛 `RuntimeException`、CLI 报错「旧池保留，可重跑」并退出失败（不输出服务端错误原文）；临时键由 `finally` 清理，且因前置保护即使 `DEL` 失败也维持有限 TTL 自动消亡。
  - **换入结果未确认（结果不明）**：向 Redis 发出换入 `EVAL` 或空海直接 `DEL` 后抛出异常（含权限异常）、返回 `false` 或未知回执（不做错误文本/驱动猜测）→ 应用抛 `PoolSwapUncertainException`、CLI 输出「**换入结果未确认**，不保证旧池状态，可重跑」并退出失败（严禁保证旧池保留）。
  - **已换入后修复失败（已换入后告警）**：换入或空海 `DEL` 已确认成功后，`resyncRecent` 或收敛后修剪（含 `zRemRangeByRank` 返回 `false`）失败 → 池已切换为新池，**只记 warning**（不上抛、不回报「旧池保留」，CLI 按成功退出，仅报告已确认的换入/清理与累积计数而不作「容量上限内」承诺），超限或并发缺口在 120 分钟窗口内可待定时 `pruneAndRestore()` 重试，超窗或持续超限须重跑 `can:rebuild-pool` 收敛。重建排序为快照近似最新，并发写入以换入后 `resyncRecent` 收敛（不保证换入前所有瞬时态毫无重排）。用于池键丢失 / 大面积漂移 / 首次部署的恢复；Redis 侧 `seen` Set 不由 PG 或 `can:rebuild-pool` 恢复，换入结果未确认（`PoolSwapUncertainException`）时须运维重跑收敛。
- 所有权边界：池键只由「HTTP 事务提交后投影 / 处置事件监听器 / Crontab 维护 / 重建命令」四类路径写入，其他模块只读 Safety 事件不直接触碰池键。

## 7. 并发约定（行锁顺序）

| 顺序 | 表 | 约定 |
| --- | --- | --- |
| 1 | `users` | 发言写路径先经 Identity Facade 锁用户行，校验禁言 / 封禁 / 分身归属 |
| 2 | `personas` | 分身归属校验在用户行锁之后 |
| 3 | `cans` | 删除 / 评论 / 共鸣写路径锁父罐行（`lockForUpdate`）复核可见性；Safety 处置事务同样先锁父罐 |
| 4 | `can_participants` / `comments` / `can_likes` | 身份与内容写入在父罐行锁之后 |

事务内禁止 Redis / HTTP I/O；跨模块联动（捞罐池投影等）一律提交后执行。

## 8. 测试

- 集成（真实 PostgreSQL + Redis，`IDENTITY_TEST_*` 门控）：`tests/Feature/Can/`
  - `CanMigrationTest`：五表迁移 / 约束 / 索引 / 回滚重放（迁移不播种正式海）
  - `CanApiTest`：真实 HTTP 覆盖海列表、发布身份规则、敏感词、内容边界、SMALLINT 越界、
    禁言 / 封禁、限流 429、分页与游标（跨海复用 400、假日期 400）、可见性矩阵、拉黑过滤、删除幂等、UUID 归一化
  - `CommentApiTest`：评论身份锁定 409、引用规则（同罐可见 NORMAL，否则 404）、折叠占位与 reply_to 归 null、
    拉黑库侧过滤、计数、分页游标域绑定、限流、内容边界
  - `LikeApiTest`：点赞 / 取消幂等与原子计数、`liked_by_me` 批查、可见性 404、限流、多进程并发重复点赞恰好计数一次
  - `CanPoolTest`：评分公式（红利 / 衰减 / 封顶）、按 PG 状态投影（发布 / 删除 / 评论计数 / 恢复 PUBLIC）、
    候选过滤（私有 / 本人 / 拉黑 / 漂移成员）、seen 去重与 TTL 续期、多进程并发捞取不重复投递、
    真短批快照停止与下请求命中 / 满批同请求继续 / 600 条预算保护 / 短批剩余候选重试 / 双向拉黑竞态、
    修剪保留最高分与窗口恢复 / 两海隔离与 Crontab 汇总、
    按海重建幂等与故障分类（WRITE_TEMP_SCRIPT 首次 EXPIRE ACL 预检与 5000 条分片写入 /
    ZUNIONSTORE 清除 live TTL 并保留临时 TTL / ZUNIONSTORE+DEL ACL 拒收与临时 TTL 保留 / 未收到已执行换入回复 /
    空海 DEL=0/丢确认/ACL 拒收区分 / 换入后修剪 false 超限记 warning 且不作容量承诺 / 超窗后重建）、
    暗隐藏经事件移出池、pick HTTP 边界（鉴权 / 严格入参 / 404 / 空池 / 限流）
  - `CanReportTest` / `CommentReportTest`：CAN / COMMENT 载体接生产 TargetRegistry——可见性解析、固定标签、
    拉黑 / 隐藏不可报、达阈值自动处置（暗隐藏 / 折叠 + reply_count 同步）、处置器对状态不符目标返回 null
  - `DiscoveryApiTest`：发现流完整契约——鉴权、严格查询参数白名单与空配置行为（空白名单空页 / 带 sea_id 统一 404）、
    白名单聚合与预警海强制排除、可见性矩阵（已删 / 私密 / 暗隐藏 / 本人公开 / 本人暗隐藏全排除）、
    双向拉黑过滤先于分页（无假空页）、同微秒跨海排序与游标翻页、跨域 / 跨海 / 跨模式 / 跨账号游标拒绝、
    等回应生命周期（关评排除 / 首评退出 / 作者自评退出 / 折叠归零重进）、只读零副作用
    （`seen` / 池分值 / 评论计数 / 通知已读不变）、1 条 vs 20 条查询次数一致、原海列表与捞罐回归
  - `CommentContextTest`：评论定位与双向翻页完整契约——鉴权与 radius / direction / cursor / limit 白名单、
    锚点不可定位统一 404（跨罐 / 已删 / 折叠 / 拉黑 / 父罐不可见 / 形状非法）、首尾与中间锚点 radius 语义
    （探测行不出站、锚点一次、游标 null 边界）、M6 通知与 M7 我的评论两种入口定位同一目标、同微秒不同 ID 稳定排序、
    双向翻页拼接无重复遗漏（含翻页间删除与拉黑）、折叠占位 / 引用被拉黑清空 / 分身软删与注销渲染、
    原单罐游标与跨方向 / 跨罐 / 跨账号游标拒绝、浅层与深层定位 SQL 次数一致
  - `DiscoveryMigrationTest`：M8 部分索引迁移——精确定义、从 M7 升级 / 回滚 / 重放 / 全新建库、
    参数化 EXPLAIN (ANALYZE, BUFFERS) 核验发现流首屏 / 深页 / unanswered 与评论定位双向均按索引序扫描无额外 Sort
- 容器装配契约（`tests/Unit/ContainerTest.php`）：Can 系服务单例、控制器构造注入与每请求重建。
