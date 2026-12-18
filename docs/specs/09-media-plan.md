# M9 图片媒体实施计划

> [新版实施方案](12-delivery-plan.md) · 本期暂缓 RustFS / S3 客户端接入。图片、语音与注销清理按新版方案实施。

状态为提案。参考 [总纲](../../PROJECT_SPEC.md)、[Identity](01-identity.md)、[Can](04-can.md)、[Chat](05-chat.md)、[M8](08-discovery-plan.md)。目标是在同一套上传、校验、授权与清理机制上依次交付图片罐头、图片私聊和真身头像。三种用途分别开关，先跑通一张图片。

## 1. 基线与要定稿的边界

- 已有 [storage.php](../../config/storage.php) 的 RustFS 内外 endpoint、bucket、region、path-style 和签名时长配置。项目未完成 S3 客户端接入；[CleanupConsumer](../../app/queue/redis/slow/CleanupConsumer.php) 仍抛未实现异常。RustFS 由独立设备提供，不能把外部存储调用放入 HTTP/WS Worker 或数据库持锁阶段。
- Can 目前要求文字，尚无 media_items；Chat 表 CHECK 已允许 IMAGE，发送只实现 TEXT，未读只计对方 TEXT。Identity 禁止直接提交 avatar_key。先扩展读端，再开放写入，不能只放宽校验。
- 推荐首版只接静态 JPEG/PNG，单张原始文件至多 8 MiB、解码后至多 1600 万像素、最长边不超过 8192 像素，罐头先 1 张再扩到 3 张并保留必填文字；私聊一条一图；真身头像一张。数值为建议，需按设备内存、带宽和压缩效果确认。评论图片、纯图罐、动图、语音、视频、任意附件、分身自定义头像后置。
- 上传授权不是展示授权。M9 默认仅面向受控内测，公开开放前单独确定内容治理、举报取证和删除保留制度。本期不实施人工审核后台。

## 2. 模块和数据归属

建议新增独立的底层 Media 模块，负责文件生命周期。更新总纲依赖矩阵，Identity、Can、Chat 经 MediaFacade 绑定和获取受控资源；Media 不反查这三个模块的表，不反向依赖 Identity。HTTP 层沿用 AuthMiddleware 获取主体。资源读取入口由拥有业务权限的模块提供，不能凭 media_id 任意获取文件。签名与对象客户端放 app/support/Storage。若不接受新增底层模块，先定依赖图，不把所有图片塞进 Can 造成 Identity 反向依赖。

| 存储 | 拟增字段与约束 | 归属 |
| --- | --- | --- |
| media_assets | UUID id、owner_id、purpose、state、临时 key、成品 key、实际 MIME/字节/宽高/摘要、过期和处理租期、绑定类型与资源 ID、创建更新时间 | Media；对象 key 唯一，状态和绑定成组约束，按 state、时间、id 支持分批恢复 |
| cans.media_items | JSONB 仅有序保存本罐 media_id，默认空数组，限制数组形状 | Can；保持旧文字罐可读，禁止客户端传入 URL 或 key |
| messages.body | IMAGE 只持有 media_id，客户端请求类型和结构严格验证 | Chat；沿用 seq、client_msg_id 及原有消息表 |
| 真身头像引用 | 实施前核实现有 users.avatar_key 类型及存量；兼容时存受控引用，否则新增可空 avatar_media_id | Identity；分身沿用 avatar_code |

跨模块只保留逻辑引用。一个资产只允许一次绑定，同一文件在两个用途使用必须重新上传，不按跨用户摘要公开复用。服务端在业务事务内调用 MediaFacade，按 owner、purpose、READY 和未过期条件更新，受影响行数必须等于去重后的资产数。批量按 UUID 固定顺序锁定，展示顺序按原数组。先遵循用户对/用户/分身/业务资源现有锁序，媒体行最后，绑定失败回滚发布、计数、消息 seq 和预览。绑定与释放不可因跨模块而拆成两个独立提交。

## 3. 上传、校验和清理

~~~text
客户端申请 → UPLOADING → 直传私有临时区 → complete → VERIFYING
                        ↓ 过期                         ↓ 校验失败
                    清理临时件                    REJECTED → 清理
                                                     成功 ↓
                    未绑定超时 ← READY ← 生成独立、不可覆盖的干净成品
                                  ↓ 同事务认领
                                BOUND → 解除引用 → DELETE_PENDING → DELETED
~~~

1. 签发前限制单账号频率、并发未完成数量和总字节预算。用途为 CAN_IMAGE、CHAT_IMAGE、AVATAR。随机临时 key，不采信文件名/路径。签名限定方法、临时对象和有效期；按 RustFS 实测能力强制上传长度约束，如 PUT 无法可靠限制，选择可验证的上传策略再开放。签名基于客户端实际访问的主机生成，不能事后替换域名。私有桶禁止匿名列举和读取。
2. complete 只把本人 UPLOADING 条件改为 VERIFYING，提交后向慢队列 media-verify 投递 ID。已处理请求重复返回当前状态。超时不等同上传失败，先查状态。队列丢失由扫描超时状态重投；慢队列未启用时禁发新上传凭证。
3. 慢 Worker 以短租期领取，事务外有界下载，校验实际字节、文件签名、格式、帧数、尺寸与像素预算。在受限进程解码，按方向纠正后重新编码并去除 EXIF/GPS，生成缩略图和展示图。校验过的字节直接用于生成独立成品。不能验证后继续读取可被相同上传签名覆盖的原对象。用尝试版本区分成品路径，只有仍拥有租期的处理者能提交 READY，失败产物可清理。
4. 预签名到期前原始 PUT 可能重放。临时区配置生命周期兜底并在签名失效后扫描清除，原件永不对外。清理服务按 id 和状态认领，事务外删除，确认后更新状态；过期任务不能删除已绑定资产。无权访问或网络错误与对象不存在分开处理，失败重试有上限和告警。
5. 删罐、头像替换、账号注销清理头像、后续消息撤回时，同事务登记需要释放的资产。暗隐藏、拉黑和临时封禁仅影响访问。已注销者历史罐头和会话按原保留契约处理，不能按 owner 整桶删除。待处置证据留存期限尚未确定，物理删除前必须确认保留策略。

## 4. HTTP 与权限

首个联调示例：A 申请上传，收到临时直传地址，在客户端完成上传后确认；轮询本人状态到 READY，再将返回的 ID 用于现有发罐接口。请求顺序如下，示例 ID 用占位符。

~~~text
POST /v1/media/presign   {"client_upload_id":"<uuid>","purpose":"CAN_IMAGE","mime":"image/jpeg","size_bytes":245760}
PUT  <upload_url>        使用签名要求的请求头与原始二进制
POST /v1/media/<id>/complete   {}
GET  /v1/media/<id>      等待 READY，遇到 REJECTED 停止轮询
POST /v1/cans            {"sea_id":1,"identity_mode":"PERSONA","persona_id":"<persona_uuid>","content":"今天的海","media_ids":["<id>"]}
~~~

PUT 仅为候选实现，若采用表单策略则按签名契约上传。发布响应超时不可自动重复发罐，先查 M7 本人列表和资产绑定状态。

所有新增路径按 /v1、登录鉴权、严格白名单。以下为候选接口，上传临时状态只允许本人查询。

| 请求 | 请求体或条件 | 返回 |
| --- | --- | --- |
| POST /media/presign | purpose、mime、size_bytes，建议 client_upload_id 作为申请幂等键 | 201，media_id、upload_url、method、必须请求头、expires_at。若采用幂等键，唯一 (owner_id,client_upload_id)，不同声明重放 409 |
| POST /media/{id}/complete | 空对象 | 202 处理中，重复完成返回现状，不重复生成成品 |
| GET /media/{id} | 仅本人 | state、可展示尺寸、失败类别，不含桶信息和访问密钥 |
| POST /cans | 在现有合法请求中加 media_ids | 201，现有罐头视图加 media_items；空数组等价于文字罐 |
| POST /conversations/{id}/messages | IMAGE，body 只有 media_id，保留 client_msg_id | 首发 201，等价重放 200，跨类型或不同资产重放 409 |
| PATCH /me | 新增 avatar_media_id；建议显式 null 清除 | 200，复用资料响应，仍拒绝 avatar_key |
| GET /cans/{id}/media/{mediaId} | 重查父罐可见性、附件归属及版本 | 只签该资源短时访问链接 |
| GET /conversations/{id}/messages/{seq}/media | 成员、拉黑、消息类型及未撤回状态 | 只签该条消息的展示图 |

头像通过已有真身视图的 avatar_url 提供，不把可反推账号的头像关联到分身。公开主页和聊天亮相分别遵守原准入；对批量结果统一取元数据、本地签名，禁止每条远程 HEAD。罐头详情、单海、捞罐、M7 我的罐头/共鸣、M8 发现复用同一白名单；M7 评论摘要与 M6 通知不附图片。仅返回必要的媒体 ID、尺寸及授权入口，永不直接序列化内部消息 JSON。

对他人资产、无归属访问统一 404；格式或数量异常 400；状态冲突 409；频率超限 429；依赖关闭不接受新上传。访问 URL 建议 60 秒内失效，客户端按需续签。已签 URL 在窗口内可能继续有效，已下载内容不可收回。若要求权限变更立刻失效，改用逐次授权的受控读取网关。日志、队列、WS、错误信息不含签名 URL、正文、密钥和 EXIF。

## 5. 消息和兼容性

- 在 MessageService 复用成员资格、用户对锁、消息幂等检查及 appendMessage。先识别等价重放再认领媒体，否则成功请求重放会被 BOUND 误拒。IMAGE 预览固定为「[图片]」，未读改为对方 TEXT 或 IMAGE；SYSTEM_REVEAL 仍不计数。WS 只传刷新信号。
- MessagePresenter 当前直接使用 body，必须改为按类型构造输出白名单。旧客户端能识别未知类型或已完成升级后再发图。关闭上传开关仍须读历史媒体。聊天图片按会话权限读取，不继承已删除来源罐头的授权。
- 先在独立分支评估 async-aws/s3 与 aws/aws-sdk-php 之一及受限图片解码依赖，核对 composer.lock、PHP 8.3 镜像和实际 RustFS 签名兼容性。复用 config/storage.php，显式连接/请求超时，凭据从配置读取。依赖安装按项目 --no-scripts 约束保护入口文件。当前规划未安装或选定 SDK。

## 6. 分批实施与验收

| 批次 | 文件与工作 | 放行条件 |
| --- | --- | --- |
| 9.0 | 总纲依赖图、config/storage.php、ProductionGuard、镜像及客户端协议 | 隔离测试桶完成真实手机可达地址签名、过期、大小限制和私有读取验证 |
| 9.1 | Media 模型、Facade、上传控制器、慢消费者、CleanupConsumer、Crontab | 上传至 READY，重复回调、伪造格式、超限、租期失效、重放覆盖、孤儿清理均验证 |
| 9.2 | Can 新迁移、发布与删除、CanPresenter、M7/M8 列表 | 单图完整走通后扩多图；并发抢同一资产仅一次成功，失败发布资产不丢 |
| 9.3 | Chat 消息、预览、未读、受控读取 | 并发幂等、跨类型冲突、拉黑、历史恢复、断线补拉和旧文字回归 |
| 9.4 | Identity 头像替换、注销、作者批量展示 | 替换释放正确，分身和未亮相会话没有真身头像，旧图续签被拒 |

测试按 tests/Feature/Media、Can、Chat、Identity、Notification 拆分。存储适配器用可控假实现覆盖故障，再用专用隔离桶验证真签名；无测试桶只报告未验收，严禁使用生产桶。验收还要模拟删除与绑定并发、慢消费者崩溃后重启、旧签名覆盖临时件、异常退出后补偿、不同用户和用途越权、同页多图 SQL 与外部请求数。记录校验积压、失败原因、存储占用与未清临时件。回退先关写，保留读、清理和兼容表，不直接回滚含已绑定数据的迁移。其余流程见 [共用约束](08-11-roadmap.md)。
