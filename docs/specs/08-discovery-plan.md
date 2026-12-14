# M8 内容发现与评论定位实施计划

状态为实施提案。基线为 de201ce 加当前工作区 M7，正式规则见 [总纲](../../PROJECT_SPEC.md)、[Can](04-can.md)、[通知](06-notification.md) 和 [M7](07-personal-center-plan.md)。本文的新增路径、阈值与产品行为均待定稿。

## 1. 验收故事与边界

A 在海 1 发了一条允许回应的公开罐。B 不必先选海，在「等回应」里看到并评论。A 从 M6 通知直达 B 的那一层，即使它位于数百条评论中间。B 从 M7 我的评论能打开同一上下文。A 刷新「等回应」后该罐退出，仍可在「最新」查看。

现有 GET /v1/seas 负责海目录、warning_banner 和 allow_real_only；GET /v1/cans 必填 sea_id；POST /v1/cans/pick 已按海做零回复加权、随机认领和 seen 去重。原三条接口不变。新增发现列表供主动浏览，读取不消耗捞罐名额。首版不做热榜、个性化画像、关注关系、全文搜索、跨海随机捞罐或曝光明细表。

## 2. 建议定稿的产品规则

| 入口 | 集合与顺序 | 特殊处理 |
| --- | --- | --- |
| 最新 | 已准入海的他人 PUBLIC，按 created_at、id 双降序 | 允许关评罐；统一排除本人所有罐，作者自查走 M7 |
| 等回应 | 最新集合中 allow_comment=true、reply_count=0 | 不给热度加权；不设时间截断，先看新内容，旧内容仍可翻到 |
| 单海 | 继续原列表；等回应可加 sea_id 限定 | 保留原海内作者自见规则，发现接口与原列表文案分开 |
| 捞一罐 | 沿用 CanPool::pick | 无候选时展示切海或浏览最新入口，不自动清空 seen |

两个模式都排除作者自己的全部内容。否则作者看到自己的公开罐却看不到自己的暗隐藏罐，就能通过发现列表推断处置状态。发布成功跳详情或 M7，不在发现流临时插入本人卡片。

reply_count 统计 NORMAL 评论，含作者自评，折叠后可能重新归零。首版建议将入口命名为「暂无评论」，避免承诺无人回应。若产品要统计首次他人回复，需要另定本人、自评、折叠和删除口径，不能用该计数代替。

**跨海是产品决策点。** 现有海有 warning_banner，跨海展示不能跳过应有的提示。建议首版仅聚合运营明确允许跨海展示的海，使用配置白名单（空集合不聚合，禁用入口），不默认把现有海全部公开到聚合流。带提示海建议首版排除，仍可从海目录进入；若允许运营开启，客户端必须在卡片正文之前展示提示。客户端按 sea_id 关联 /seas，未知海不先展示正文。若运营需要动态管理，再评估新增海字段。allow_real_only 仍约束发言，列表不替代写入校验。

## 3. HTTP 提案

全部挂 AuthMiddleware，GET 严格查询参数白名单。按 /v1 注册独立路径，不放宽现有 /cans 的 sea_id 校验。

| 路径 | 参数 | 成功 data |
| --- | --- | --- |
| GET /v1/discovery/cans | mode 必填 latest 或 unanswered，sea_id 可选正整数，limit 默认 20 范围 1–50，cursor 可选 | {items: [CanPresenter 视图], next_cursor} |
| GET /v1/cans/{canId}/comments/{commentId}/context | radius 默认 10，建议 1–20 | {items, anchor_id, older_cursor, newer_cursor} |
| GET /v1/cans/{canId}/comments/context-page | direction 必填 older 或 newer，cursor 必填，limit 默认 20 范围 1–50 | {items, next_cursor}，只沿请求方向继续 |

发现接口传 sea_id 时仍须属于允许集合，未知或未开放统一 404。空页 200。未知参数、非法模式、越界、游标跨账号/海/模式/方向均 400。客户端仅能提交目标资源 ID，不传作者。例如 GET /v1/discovery/cans?mode=unanswered&limit=20。没有结果时 data 返回 {"items":[],"next_cursor":null}。

定位从 M6 target 或 M7 comment.id + can.id 进入。先按现有规则鉴权父罐，再查同罐且可见的锚点。错误罐、删除、拉黑、折叠的锚点统一不可定位，返回 404，客户端可重新请求原罐详情；不返回被隐藏的具体原因。周边评论遵循现有规则，折叠占位，删除与拉黑过滤，引用失效清空。先后两侧各取 radius+1，去掉探测行，最终旧到新，锚点只出现一次。无更多时对应游标为 null。后续向前用最老可见项，向后用最新可见项，严格不包含边界。单侧翻页后 UI 保留另一端游标。不得向旧客户端改变 GET /comments 的响应结构。

## 4. 查询、文件和迁移

1. app/Modules/Can/routes.php 新增路由，Controller/DiscoveryController.php 做输入解析，Service/CanService.php 增加发现查询，复用 ListQuery、KeysetCursor、CanPresenter、SafetyFacade。不要把 scopeVisibleTo 单独用于公共聚合，它还允许本人私密与暗隐藏。明确 PUBLIC 和 author_user_id 不等于登录人，批量取双向拉黑集合后库侧排除，过滤在 limit+1 之前。
2. 发现游标域绑定账号摘要、mode 与海范围，主键为 UTC 微秒时间和 UUID。集合实时变化，收到首评即退出，折叠后重新进入时首屏刷新可见。客户端切标签、筛选或账号清游标，按罐 ID 去重。不把游标当鉴权，配置改变后重新按当前白名单过滤。
3. 在 CommentController、CommentService 扩展定位和双向阅读。复用 CommentPresenter 与 [原评论索引](../../database/migrations/20261205010000_create_comments.php)。查询按 (created_at,id) 严格比较，较旧一侧倒排取数后反转，较新一侧正排。上下文游标独立绑定本人摘要、can_id、方向，不接受原单罐游标。避免循环调旧 API 和 OFFSET。引用处理用整页批量渲染。
4. 现有 idx_cans_sea_created 可服务单海；跨海先在隔离库比较不同海占比和高拉黑比例。候选索引为 cans(created_at DESC,id DESC) WHERE visibility='PUBLIC'，零评论多页扫描成本明显时再评估额外部分索引 WHERE visibility='PUBLIC' AND allow_comment AND reply_count=0。检查参数化 SQL 实际执行计划及评论写入成本，不预设两个索引都必要。
5. 本期不新增业务表和 Redis 键。若增加索引，使用新 Phinx 迁移，更新测试迁移头，验证 M7 升级、回滚和重放。不要修改原有索引。

## 5. 分批实施与验收

| 批次 | 交付 | 放行条件 |
| --- | --- | --- |
| 8.0 | 运营海范围、提示、零评论定义、接口定稿 | 有至少两个明确允许的测试海和一个排除海；空配置不会意外放开 |
| 8.1 | 跨海最新与暂无评论、配置、游标 | 匿名/真身混排，跨海权限和跨域游标验证；单海及捞罐回归 |
| 8.2 | 评论定位和前后翻页 | M6、M7 两种入口可定位同一目标，首尾和中间无重复遗漏 |
| 8.3 | 查询成本、客户端契约、灰度 | 记录首屏和深页 EXPLAIN、1 条与 20 条查询次数及可回退方案 |

新增 tests/Feature/Can/DiscoveryApiTest.php、CommentContextTest.php。至少覆盖：

- 同微秒多海罐头、已删、私密、本人公开与本人暗隐藏都排除、双向拉黑、关评、本人自评、折叠归零与首评并发；连续多条不可见记录不产生假空页。
- 首尾锚点、同微秒不同 ID、跨罐伪造、锚点在点击前失效、翻页间删除、引用被拉黑、分身软删、注销；一次定位不随所在页深增加查询次数。
- 校验发现请求前后 seen 集合、池分值、评论数、通知已读均不变；不展示被排除海。M7 个人历史与原 /cans、/comments 不改变。
- 观察两类入口空页率、首屏耗时、定位 404 比例。可用 PG 统计公开可评罐 24 小时内首条他人 NORMAL 评论占比，按完整观察窗分组，明确这是当前存续数据口径。没有来源埋点时不能把变化归因于发现页。

## 6. 发布与回退

先发查询和索引，再开放已批准海、最后开放客户端入口。回退先关闭跨海入口，M6/M7 点击退回原罐详情。原有单海接口和捞罐池继续工作。开工与验收按 [四期共用约束](08-11-roadmap.md) 执行。
