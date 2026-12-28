# 全海发现、注销、会话、媒体与通知 · 接口增量

本页描述当前后端实现。与前期提案不同的地方以本页为准。路径均在 /v1 下，需登录。新增迁移版本 20261218020000 至 20261218070000。部署需重建镜像、迁移并重启全部常驻进程。正式清理会删除数据，回退代码无法恢复已删除内容。部署前核对备份、时区和定时任务。

## 全海发现与账号

- 发现流两种模式默认聚合所有海，新增海自动进入。每项都有可空 warning_banner，客户端应在内容之前展示预警。老游标作废，从首页重拉。
- 两种注销入口均立即吊销会话及设备绑定。按应用时区加一个自然月，月底不溢出。到期前原绑定身份成功登录取消注销。旧令牌不会恢复，刷新和注册票据不取消注销。冷静期不允许新建私聊、向其发送或查看其主页，已有内容按原权限保留到期。
- 每分钟按 PG 时钟处理最多 100 个到期主体。最终注销记录驱动后续清理，每轮取 50 个未完成账号，失败保留重试。真身罐头连同整罐评论、共鸣、参与记录和附件删除。分身罐头及其内容保留，作者匿名化。存续罐头中的评论与共鸣保留。普通私聊仅当双方均最终注销才清除。本人通知收件箱和公告已读记录清除。举报不清理。真身罐头从 PG 清除时同步登记捞罐池移除任务，Redis 失败保留待办。
- 单个账号失败后按 2 至 60 分钟退避，其他账号继续。历史已删账号只有经人工核实原注销证据后才可运行 `php webman identity:confirm-historical-deletion <uuid> --confirmed`。该命令拒绝现存账号，重复登记无副作用，登记后定时清理不可逆。降级前必须核对未决注销、媒体、闪聊和会话重开数据，新迁移会拒绝直接丢弃这些状态。

## 普通会话

会话列表、从内容发起和消息列表增加 closed、close_version、reopen_requested、peer_requested。以下 POST 均传当前整数 close_version。过期操作收到 409 后刷新。

- /conversations/{id}/close 关闭双方发送、亮相，保留历史、已读、举报与原撤回权限。
- /conversations/{id}/reopen 本人同意重开。另一方同意后立即生效。重复同意不能代表另一人。
- /conversations/{id}/withdraw 撤销本人尚未生效的同意。拉黑清空待处理意愿，解除拉黑不重开。双方同意必须在最近一次拉黑之后。对方注销后仍可关闭或撤销本人同意。

## 临时闪聊

仅限真身，进入前提示对方能看到真身资料。WebSocket 成功订阅本人私有频道后每 10 秒发送 pusher:ping。在线租约 60 秒。正常断开或退订按服务端记录的时间起算，重新订阅需使用新连接。进程丢失且没有关闭记录时，从最后一次可信心跳起算，租约失效后不再额外延长 60 秒。在线凭据和心跳全丢失时结束闪聊。客户端不能依赖默认的长心跳间隔。

1. GET /flash-match/tags 取标签。POST /flash-match 传 client_request_id（UUID）、tag、socket_id，拒绝分身字段。排队 30 秒。加入时和定时任务均尝试匹配。PG 按标签和下次检查时间轮转，每次最多检查 100 个候选，用户对锁与请求行锁下成交。Redis 只负责实时在线信息。每人同时最多一个等待或已成交请求。
2. GET /flash-match/{request_id} 只读查询本人状态，每人每分钟最多 60 次，等待时低频回查，收到 FLASH_SYNC_REQUIRED 后立即刷新。返回 state、request_id、conversation_id、peer、expires_at。DELETE 同路径取消等待。状态为 WAITING、CANCELLED、EXPIRED、MATCHED、ENDED。
3. MATCHED 复用原消息接口，仅文字。独立于普通列表、置顶、归档、未读汇总与离线推送。POST /flash-match/{id}/leave 传空对象结束。断线后同一登录会话重新订阅，再 POST /flash-match/{id}/reconnect 传新 socket_id。
4. 主动离开立即结束，任一端检测到断线满 60 秒或连续 5 分钟无新消息即结束。状态和消息入口直接判断时限，定时任务每 2 秒分批处理到期检查，数据清理可能有延迟。匹配、结束提醒通过 chat-realtime 队列发送，需启用 WS_ENABLED 和 QUEUE_FAST_ENABLED。结束后删除会话、成员和消息，保留请求终态用于幂等，从申请起满 7 日清理。客户端需清除本地副本。

## 媒体

独立 Media 模块负责文件，业务模块拥有读取授权。尚未绑定 MediaStorage，申请上传返回 503。后续接入须实现私有桶临时直传、限制实际字节、按临时前缀到期清理重放上传及过期孤儿对象、受控短签名。处理进程依赖 GD、EXIF、FFmpeg、prlimit，需 QUEUE_SLOW_ENABLED=true。禁止把原始上传直接对外展示。

MEDIA_CAN_IMAGE_ENABLED、MEDIA_CHAT_IMAGE_ENABLED、MEDIA_CHAT_VOICE_ENABLED、MEDIA_AVATAR_ENABLED 默认为 false。接入存储后按用途单独开启。关闭后停止申请、首次确认和新绑定，历史读取和后台清理继续。

1. POST /media/presign 传 client_upload_id、purpose、mime、size_bytes。图片限 JPEG/PNG、8 MiB、1600 万像素、单边 12000。语音限 audio/mp4、2 MiB、单音轨单声道 AAC-LC，音轨时长为 1 至 60 秒，核对实际解码样本并裁掉 AAC 帧填充。临时上传申请 15 分钟内有效，单个上传签名最长 300 秒。
2. 上传后 POST /media/{id}/complete 传空对象。GET /media/{id} 查询。仅 READY 可在 24 小时内一次绑定。处理与清理共用 cleanup-low，验证最多尝试 5 次，失败后释放待处理额度，删除失败持续重试。写入成品前登记清理记录，成功发布后撤销该记录。签名到期后再次清理临时路径。任务仅携带资产 ID 或已在库中登记的到期对象路径。
3. CAN_IMAGE 在 POST /cans 传至多一个元素的 media_ids，保留文字。CHAT_IMAGE 和 CHAT_VOICE 在原发送接口传 msg_type 为 IMAGE 或 VOICE，body 仅 media_id，沿用 client_msg_id。头像 AVATAR 在 PATCH /me 传 avatar_media_id 或 null。撤回开关仍默认关闭。
4. GET /cans/{id}/media/{mediaId}、GET /conversations/{id}/messages/{seq}/media 或头像 avatar_url 路径，重新鉴权后返回 url、expires_in、图片 thumbnail_url。已签出的链接在 60 秒内可能仍可访问。

## 公告和离线推送

- 运营在服务端用 php webman announcement:publish "标题" "正文" 7 发布有效 7 天的全员公告。GET /announcements 返回有效公告与独立 unread。POST /announcements/{id}/read 传空对象，只标记本人。
- 离线推送默认关闭。统一 HTTPS 网关需支持 Bearer 认证和按 Idempotency-Key 去重，POST JSON 含 vendor、token、body，仅发送通用文案。仅 2xx 且响应 accepted 为 true 视为网关接受。启用前验证服务方、凭据及重试幂等，配置 OFFLINE_PUSH_ENDPOINT、OFFLINE_PUSH_TOKEN、OFFLINE_PUSH_ENABLED=true 与 QUEUE_FAST_ENABLED=true。未接入具体厂商账号。
- 私聊或互动提交后投递 push-high，消费时复查未读、来源权限、拉黑、用户和设备有效性，仅有有效在线会话时跳过。每台设备单独排队和重试，载荷只携带事件定位和设备摘要。仅当网关返回 HTTP 400 或 410 且 code 为 INVALID_TOKEN 时移除仍匹配的旧令牌。公告不走私聊或互动未读。无个人推送偏好、免打扰和审核结果通知。

## 隔离验收

使用项目规定的隔离 PG 与 Redis DB 15、重建的 dev 镜像和独立卷。运行 vendor/bin/phpunit 后单独运行 php tests/smoke/flash.php start，回环端口 18989 与 3232 需空闲，输出 FLASH_WS_OK 表示两端真实订阅且回查到同一会话。不要在共享环境运行。
