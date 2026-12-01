# specs 目录

按模块拆分的详细设计文档。PROJECT_SPEC.md 仍是总纲，模块细节以本目录为准。

- 00-foundation.md    基础设施、compose、PG/Redis/RustFS 封装、中间件与异常规范（待写）
- 01-identity.md      第三方登录（微信 / QQ）、双 Token 会话、一次性票据、绑定与注销、封禁注销入口、上游网关与部署约束（已实现）
- 02-safety.md        穿透马甲双向拉黑、敏感词初筛、举报权重与自动 Shadowban、多维封禁（待写）
- 03-can.md           情绪之海、罐头/评论、can_participants 单帖映射、Redis 捞罐算法、媒体直传（待写）
- 04-chat.md          匿名发起私聊、seq 增量同步、WS 票据与长连接、亮真身状态机、闪聊撮合（待写）
- 05-notification.md  站内通知、脱敏推送策略、APNs/FCM/华为OV荣适配器与 PushConsumer（待写）
- 06-admin.md         后台鉴权、Shadowban 人工复核队列、确认封号与内容恢复（待写）
