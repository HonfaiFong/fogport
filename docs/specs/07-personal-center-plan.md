# M7 个人中心实施计划

状态为待确认提案，基线为本地 main 的 de201ce。本文不代表接口已上线。以 [项目总纲](../../PROJECT_SPEC.md)、[跨模块约定](00-conventions.md)、[身份](01-identity.md)、[Can](04-can.md) 与 [通知](06-notification.md) 为现行契约。

## 1. 产品目标与交付边界

用户更换设备后，登录同一账号，可以跨海找回自己发布的罐头、写过的评论和当前共鸣的内容。每条记录能打开仍有权限查看的原罐。用户可沿用已有操作删除自己的罐头、取消共鸣。其他人从公开主页看不到这三份列表。

验收故事：A 以真身在海 1 发公开罐，以分身在海 2 发私密罐，再给 B 的旧罐评论并共鸣。A 重新登录后，三个标签都能找到对应内容。B 看不到 A 的私密罐，也不能按 A 的账号或分身查询其活动。B 删除原罐后，A 刷新评论和共鸣页都不再出现该罐。

| 入口 | 现状 | M7 动作 |
| --- | --- | --- |
| 我的资料、绑定、注销 | Identity 已有 GET/PATCH/DELETE /v1/me、/v1/me/identities | 保持响应，沿用现有资料字段，自定义头像仍待媒体模块 |
| 分身管理、公开真身主页 | /v1/personas、/v1/users/{userId} | 保持独立，不新增他人的历史内容入口 |
| 黑名单、互动通知、会话 | /v1/blocks、/v1/notifications、/v1/conversations | 客户端沿用原入口，不将历史评论当未读消息 |
| 罐头与评论 | GET /v1/cans 必填 sea_id，评论按单罐从旧到新读取 | 新增跨海本人发布、本人评论两个列表 |
| 共鸣 | 现有点赞、取消与 liked_by_me，未提供反向列表 | 新增按共鸣时间排序的本人列表 |

交付单位为当前后端仓库的接口、索引、测试与联调说明。客户端页面、个人中心聚合接口、总数徽标、按分身或海筛选、他人作品、收藏、浏览历史、评论删除、内容编辑、人工审核均不在本期。后续若需要统计，按相同可见集合计算，避免用原始行数暴露不可见内容。

## 2. 建议先定稿的产品规则

| 问题 | 推荐行为 | 对用户的影响 |
| --- | --- | --- |
| 真身与分身是否分开 | 按登录账号合并，单条仍按发言时绑定的帖内身份展示 | 不因分身软删除或一次性分身未列入管理页而丢失历史 |
| 哪些罐头出现在“我发布的” | 包括自己的公开、私密、暗隐藏，排除已删 | 私密显示 PRIVATE，暗隐藏仍显示 PUBLIC，不提供暗隐藏筛选与计数 |
| “我的评论”按罐头还是发言展示 | 每条评论或回复一项，含给自己写的评论；同罐多条不合并 | 能逐条找回发言，按评论时间倒序 |
| 折叠、删除与拉黑 | 自己的折叠评论保留占位；已删评论、不可见父罐整项排除 | 父罐仍可见但被引用者不可见时，仅清除引用 ID |
| “我的共鸣”是否保留取消记录 | 仅显示 can_likes 当前行，包含自赞。取消后消失，再次共鸣按新时间排序 | M6 的历史通知可保留，不据此恢复已取消的共鸣 |
| 点击评论如何定位 | 先打开原罐并携带评论 ID；已加载时高亮 | 当前单罐评论只能向后翻页，首版不承诺直达深页，不让客户端无限翻页 |

若必须点击即定位任意楼层，单独设计按评论 ID 加载上下文的接口，同时服务 M6 与 M7，明确前后游标、折叠与引用权限后再排期。

## 3. HTTP 契约提案

由 Can 在 [routes.php](../../app/Modules/Can/routes.php) 注册独立的 /v1/me 路径并显式挂载 AuthMiddleware。URL 属于“我”，数据和授权仍归 Can。不要把实现放进 Identity，也不假设同前缀会继承其他模块中间件。原 GET /v1/me 和 /v1/me/identities 必须回归。

| GET 路径 | 数据来源及归属 | 降序分页键 | items 每项 |
| --- | --- | --- | --- |
| /v1/me/cans | cans.author_user_id = 登录人 | cans.created_at, cans.id | 完整 CanPresenter 罐头视图 |
| /v1/me/comments | comments.author_user_id = 登录人，父罐可见 | comments.created_at, comments.id | {comment, can}，comment 为现有评论视图，can 为下述摘要 |
| /v1/me/likes | can_likes.user_id = 登录人，父罐可见 | can_likes.created_at, can_likes.can_id | {liked_at, can}，can 为完整罐头视图 |

- 三条路由仅接受 limit、cursor。复用 JsonInput::rejectUnknownFields 拒绝 user_id、author_user_id、persona_id、sea_id、任意排序等未知参数。复用 Can 的 ListQuery::limitAndCursor，默认 20，建议 M7 明确要求 1–50，越界返回 400，原有列表的范围处理不变。空串游标按缺省，非字符串、非法或跨域游标返回 400 INVALID_PARAM。
- 只从 requireIdentity() 取用户。不接受目标账号。未登录按现有 401、封禁按鉴权中间件处理。空列表 200，data 为 {"items":[],"next_cursor":null}。列表不返回总数，不引入新错误码。
- 每页取 limit+1，按最后一条已返回记录生成下一页游标。复用 KeysetCursor 的 UTC 微秒和 UUID，域形如 me:cans:<账号摘要>、me:comments:<账号摘要>、me:likes:<账号摘要>。沿用 M6 摘要口径，不放明文账号。游标只定位排序边界，授权始终由数据库查询限定。并发增删采用实时列表语义，刷新首屏获取新活动。
- 评论中的 can 摘要仅含 id、sea_id、content_preview。建议取正文前 80 个 Unicode 字符，不拼 HTML，不带父罐作者或原始身份。comment.author 复用帖内白名单。列表不附带被引用者的正文。共鸣时间 liked_at 与罐头发布时间 can.created_at 分开返回。

评论响应 data 示例，标识符为示意值：

~~~json
{
  "items": [{
    "comment": {
      "id": "<comment_uuid>",
      "reply_to_id": null,
      "content": "今天也辛苦了。",
      "status": 1,
      "created_at": "2026-12-14T08:00:00+00:00",
      "author": {
        "mode": "PERSONA",
        "scoped_token": "<token_for_this_can>",
        "display_name": "海风",
        "avatar_code": null,
        "mood_tag": null,
        "is_op": false
      }
    },
    "can": {"id": "<can_uuid>", "sea_id": 2, "content_preview": "今天终于有时间出去走走。"}
  }],
  "next_cursor": null
}
~~~

## 4. 实现设计

### 4.1 最小改动

- 建议新增 app/Modules/Can/Controller/MyContentController.php，三个只读动作共享请求解析。新增同模块 Service/MyContentService.php 承担三条查询并复用可见父罐条件，使原有写服务不变。
- 使用已有 IdentityFacadeInterface 渲染作者，SafetyFacadeInterface::getMutuallyBlockedUserIds 一次获取双向拉黑集合。服务不持有登录人、查询 Builder 或连接。按 config/container.php 惯例装配并验证控制器每请求重建。无新增跨模块依赖。
- PostgreSQL 现有表提供完整历史。无业务新表、无数据回填、无 Redis 缓存、无新事件和队列。列表只读，不修改捞罐池、seen、通知已读、评论数或共鸣数。

### 4.2 我发布的

1. 以 Can::query() 限定当前 author_user_id，使用现有 visibleTo 范围排除 DELETED。本人列表无须额外查询拉黑集合。
2. 按本节契约做双列降序游标分页，交给 CanPresenter::renderMany 一次批量渲染，复用私密、暗隐藏映射、liked_by_me 与身份处理。禁止逐罐调用 showCan。
3. 从列表删罐沿用 DELETE /v1/cans/{canId}。成功后客户端移除并使另外两个标签失效，后续重新读取。不物理级联清空历史互动。

### 4.3 我的共鸣

1. 查询限定 can_likes.user_id。建议从 Can 模型关联 can_likes，只选择 cans.* 与 can_likes.created_at AS liked_at，明确限定列名。can_likes 主键是 (can_id, user_id)，不存在单独的点赞 id。
2. 使用 Can::scopeVisibleTo，过滤被双向拉黑的父罐作者。排序与游标比较始终使用 can_likes.created_at 和 can_likes.can_id；不要用罐头发布时间或模型默认时间。保证 liked_at 使用明确的时间转换，保留游标微秒精度。
3. 批量复用 CanPresenter。其已有对 liked_by_me 的二次批查，需处理列表取出后并发取消导致返回 false 的情况。建议本列表以命中的共鸣行作为该次读取依据，通过明确的已知共鸣集合复用渲染，普通列表继续原逻辑。禁止为了省查询将所有页面的 liked_by_me 固定为 true。
4. 取消沿用 DELETE /v1/cans/{canId}/like。若父罐已不可见，沿用原 404 并刷新，不为 M7 放宽写权限。拉黑解除后仍存在的共鸣可重新出现。

### 4.4 我的评论

1. 以 Comment::query() 限定本人、排除 DELETED。在数据库分页前校验父罐。可用可见 Can 子查询 joinSub，显式选择 comments.* 与带别名的父罐字段，避免两表 id、created_at 相互覆盖。父罐可见性和共鸣列表复用同一构造逻辑。Can::scopeVisibleTo 只处理状态和归属，双向拉黑需另加 whereNotIn。
2. 当前 [CommentPresenter](../../app/Modules/Can/Presenter/CommentPresenter.php) 的 renderMany 接收单个 Can，不能拿第一页的第一只罐头渲染整页，也不能按罐循环查询。建议保留原入口，提取共用的批量渲染逻辑，让跨罐入口传入按 can_id 索引的父罐。若需完整 Can 对象，建议用可见父罐子查询过滤评论后，一次批量加载本页父罐并复核，避免手工伪造模型；实施时优先选能一次取齐必需父罐字段的查询。
3. 批量读本页 can_participants，按 (can_id, user_id) 对应。我的评论只取当前用户，不按分身聚合。复用 ParticipantAuthorSpec::forCommentAuthor 和 renderAuthorsBatch，真身评论固定关闭守护标识，分身评论按所在罐确定 is_op 和帖内 scoped_token。缺失绑定禁止回退到 REAL。折叠行 content、author 为 null。
4. 批量读取引用目标，校验同罐、NORMAL 和对端未拉黑。目标不可见时 reply_to_id 为 null，保留本人发言。重复评论按评论 ID 映射，不能因同一罐多条评论覆盖。原罐内列表由旧到新，个人中心由新到旧，两者排序保持独立。

### 4.5 隐私与联调

- REAL 和 PERSONA 保持 [Can 现有字段白名单](04-can.md)。不得追加底层 author_user_id、persona_id 或把分身映射到真身的字段。两个账号切换时客户端清空列表和游标，丢弃上一账号的迟到响应。
- 列表与点击间权限可能变化。详情始终重新鉴权，404 时统一提示内容不可用并刷新，不区分删除、拉黑或暗隐藏。不得因 M7 将他人的暗隐藏内容作为占位返回。
- 进入个人页先取 /v1/me 和当前标签首屏，其他标签按需取。发罐、评论、点赞成功后使对应标签失效。M6 通知信号不等同于本人操作事件，不为 M7 引入新的 WS 协议。

## 5. 索引与迁移

当前 idx_cans_sea_created 以 sea_id 开头，idx_comments_can_created 以 can_id 开头，can_likes 主键以 can_id 开头。它们服务于按海或单罐查询，不直接支持按本人跨海倒序翻页。

拟新增一份 Phinx 迁移，版本晚于现有 20261209010000，实施前重新查询最新版本。仅添加以下候选索引，先以代表性数据比较首屏和深页计划：

| 索引名 | 键顺序 |
| --- | --- |
| idx_cans_author_created | cans (author_user_id, created_at DESC, id DESC) |
| idx_comments_author_created | comments (author_user_id, created_at DESC, id DESC) |
| idx_can_likes_user_created | can_likes (user_id, created_at DESC, can_id DESC) |

- 在隔离 PG 16 构造多账号、多海、同时间戳、活跃账号和高比例不可见记录，执行 EXPLAIN (ANALYZE, BUFFERS)。检查排序、扫描行数和过滤成本。小表顺扫可以合理，不禁用顺扫来制造通过。首版不预建额外组合索引。
- down 只删除本次新增索引。测试从 M6 升级、回退至 M6、重放及全新建库。同步 tests/Support/IdentityTestApp.php 的 MIGRATION_HEAD，保留历史回滚目标。已有库上线前评估表大小和建索引写阻塞，不能假定在线无锁。若需并发建索引先明确 Phinx 事务与部署方法。
- 服务回退可先恢复旧版本应用，保留兼容索引。没有业务数据需要反向转换。

## 6. 开发批次与交付证据

| 批次 | 改动 | 必须通过的验收 |
| --- | --- | --- |
| 0 · 定稿 | 确认第 2 节、接口名、评论摘要与定位范围，更新总纲与 Can 规范 | 新旧路由、可见性、身份字段逐项对齐，不增加 Identity → Can 依赖 |
| 1 · 我的罐头 | 索引迁移、鉴权路由、列表与游标、首个真实 HTTP 用例 | A 跨两海查看自己的真身和分身罐；私密可见、暗隐藏映射、删罐消失；B 无法指定 A |
| 2 · 我的共鸣 | 可见父罐查询、按共鸣时间分页、取消联调 | 先赞新罐后赞旧罐，旧罐在前；取消、重赞、自赞、双向拉黑恢复，M6 不重复通知 |
| 3 · 我的评论 | 跨罐批量身份与引用渲染、父罐摘要、原 Presenter 回归 | 同页混合多个分身、楼主与非楼主、同罐多评、折叠与引用失效；不串身份、不逐罐查询 |
| 4 · 回归交付 | 查询计划、客户端示例、正式文档索引及测试报告 | 真实 PG/Redis 定向和全量测试，记录通过、跳过、失败及联调边界；主线程独立审查 |

建议文件为 tests/Feature/Can/MyContentApiTest.php 和 MyContentMigrationTest.php，复用 CanTestCase。每个批次随功能写测试。无需等到最后一批才发现跨模块问题。

### 必测清单

1. 三个 GET 都覆盖未登录、无权限代查、合法空页、未知参数、limit 边界、数组参数、损坏游标、跨账号和跨标签游标。验证 GET /me、/me/identities、已有海列表和原评论列表保持原契约。
2. 同一账号在不同罐分别以真身、常驻分身、一次性分身发言。分身更名和软删除后按现行规则显示，匿名位无真实 ID，不同罐令牌不串用。同一罐内楼主标识与详情一致。
3. 父罐公开、本人私密、本人暗隐藏、他人暗隐藏、删除、任一方向拉黑及解除。本人评论折叠、删除、引用折叠或引用作者被拉黑分别断言。注销者历史内容按 Identity 约定展示，注销本人旧会话不可读。
4. 三个列表各构造相同微秒时间戳跨页；第一页之前插入新记录、翻页间删除或取消、全页前置不可见记录后仍有可见行。验证无错误空页、无重复，游标与最后一个实际返回项一致。
5. 相同身份与引用构成下比较 1 条和 20 条不同父罐的查询次数，检查无逐条查作者、父罐、共鸣或引用。确认读取前后通知未读、捞罐 seen、互动计数不变。
6. 用已有接口执行删除和取消共鸣，复查三个列表及 M6 通知。验证取消后重赞在 M7 置顶，M6 保留原通知及已读状态。确认从列表取到的目标在随后权限变化时仍受详情鉴权。

### 验证约束

遵循 [AGENTS.md](../../AGENTS.md) 的 CodeGraph 生命周期及隔离环境要求。仅在新建隔离 Compose、独立含 test 的 PostgreSQL 库及 Redis DB 15 中执行。核对 IDENTITY_TEST_* 后运行：

~~~sh
vendor/bin/phpunit --filter MyContent tests/Feature/Can
vendor/bin/phpunit tests/Feature/Can tests/Feature/Notification tests/Feature/Identity tests/Feature/Safety tests/Unit/ContainerTest.php
vendor/bin/phpunit
~~~

检查 Feature 实际执行数和跳过数。提交前检查新增文件、git diff --check、索引状态及各批验收记录。客户端未实际联调时仅声明后端契约已验证。未经授权不提交、不推送、不部署。
