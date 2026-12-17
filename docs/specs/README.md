# 设计规范索引

架构、领域不变量与全局清单见[项目开发总纲](../../PROJECT_SPEC.md)。模块及基础设施细节见下列规范。

- [00-conventions.md](00-conventions.md) · 模块边界、行锁顺序、提交后事件、Redis、HTTP JSON 校验与 Laravel 风格业务编码规范。
- [01-identity.md](01-identity.md) · 第三方登录、会话、绑定与注销、封禁标记、分身、设备与部署。
- [02-realtime.md](02-realtime.md) · WebSocket 认证、心跳、跨 Worker 定向路由、会话撤销及容量验收。
- [03-safety.md](03-safety.md) · 穿透拉黑、举报众包自动处置、敏感词初筛、设备指纹封禁与异步机审入口。
- [04-can.md](04-can.md) · 情绪之海、文字罐头、帖内匿名身份、评论共鸣与精准定位、随机捞罐、个人中心历史列表与跨海发现流（媒体直传待后续里程碑）。
- [05-chat.md](05-chat.md) · 文字私聊、seq 可靠同步、单向亮真身、拉黑联动与实时提醒（闪聊 / 媒体消息待后续里程碑）。
- [06-notification.md](06-notification.md) · 站内互动通知（评论 / 回复 / 共鸣）、幂等与隐私可见性裁决、列表未读已读与在线刷新提醒（审核后台与离线 Push 后置）。

Admin 的规划见总纲，详细规范待补。
