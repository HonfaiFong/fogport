# 项目开发总纲：树洞型匿名社交后端（类“一罐” App）

架构、领域规则与全局清单以本总纲为准。工程契约、Identity 与实时协议的细节见[设计规范索引](docs/specs/README.md)。

## 1. 项目定位与 AI 开发铁律（Guardrails）

### 1.1 产品核心定位

一款主打“情绪树洞 + 低压力破冰”的匿名社交 App，核心围绕“真身 / 分身双轨身份”运转：用户可以用零负担的分身在“情绪之海”倾诉、评论、随机捞罐头与闪聊；当与陌生人产生共鸣并建立信任后，可在私聊中选择单向或双向“亮出真身”，沉淀为稳定社交关系。

### 1.2 绝对禁止踩踏的架构红线（AI 写代码前必须遵守）

1. **严格采用模块化单体（Modular Monolith）**：严禁拆分为微服务，严禁引入 gRPC、Protobuf、注册中心、独立 MQ（Kafka/RabbitMQ）或 Outbox 补偿表。所有业务运行在同一套 Webman 代码库中。
2. **Webman 常驻内存防串号红线**：严禁在静态属性（`static`）、全局变量或单例 Service 中缓存当前请求的用户态（`userId`、身份信息等）。请求上下文一律挂载于 `$request` 或作为方法参数显式传递。
3. **隐私脱敏零泄露红线**：数据库永远记录底层真实 `user_id`，但任何返回给客户端的接口，在 `PERSONA`（分身）模式下**绝对禁止输出真实 `user_id`、真实头像/昵称、或可跨帖关联的 `persona_id`**。所有作者信息必须经由 `Identity\Presenter\AuthorPresenter` 统一白名单渲染。
4. **单库 ACID 事务优先**：涉及跨表强一致性的动作（如发消息+递增会话 `seq`+更新预览、举报达阈值+隐藏内容）必须在单个 PostgreSQL 事务中完成。
5. **跨模块边界隔离**：各业务模块仅允许通过对方暴露的 `Facade`（Service 接口）通信，严禁模块 A 直接读写模块 B 的数据库表；反向联动统一走进程内事件总线（`webman/event`）。
6. **禁止阻塞 Worker**：HTTP 与 WebSocket 进程严禁执行耗时外部 I/O（如调 RustFS 删图、调三方内容审核 API、发 APNs/FCM/厂商推送），必须投递至 `webman/redis-queue` 异步消费。
7. **全站防枚举 ID**：所有业务主键统一在应用层生成 **UUIDv7**（有序、无自增泄漏），前端入参严禁要求客户端直接传递匿名对象的真实 `user_id`。

---

## 2. 技术栈与运行进程模型

### 2.1 技术栈清单

| 层级 | 选型 | 说明 |
| --- | --- | --- |
| **运行环境与框架** | PHP 8.3+ / Webman 2.x（Workerman） | 常驻内存高性能框架，统一管理 HTTP / WS / 队列 / 定时任务 |
| **主数据库** | PostgreSQL 16+（`pdo_pgsql` + `illuminate/database`） | 善用 `UUID`、`JSONB`、部分索引与 `UPDATE ... RETURNING` |
| **数据库迁移** | Phinx（`robmorgan/phinx`） | webman 官方推荐方案；单库迁移，保留完整升级与回滚历史。类名须与文件名驼峰形式一致 |
| **缓存 / 队列** | Redis 7（`ext-redis` + `webman/redis-queue`） | 承担捞罐池 ZSET、去重 Set、闪聊队列及异步队列 |
| **对象存储** | RustFS（兼容 S3 协议） | 由**独立设备**提供，不在本地 compose 中启动；通过 `async-aws/s3`（或 `aws/aws-sdk-php`）对接，配置 `path_style_endpoint = true`；客户端走 Presigned URL 直传。SDK 待选型安装 |
| **实时长连接** | Webman 官方 `webman/push` | 与 HTTP 同仓库启动，单进程管理 Pusher 兼容私有频道 |
| **消息推送** | 自建统一推送抽象层（`PushChannelInterface`） | 适配 APNs + FCM + 华/米/OV/荣厂商通道，支持分阶段接入 |
| **鉴权与 ID** | `firebase/php-jwt` + `ramsey/uuid` (UUIDv7) | AccessToken（短效 JWT）+ RefreshToken（随机 opaque，可吊销）；WS 使用 JWT 授权订阅本人私有频道。协议见 [Identity](docs/specs/01-identity.md)与[实时通信](docs/specs/02-realtime.md) |
| **请求校验** | `illuminate/validation` ^11 | 声明式验证器：控制器边界统一 `app\support\Http\Validator`，严格类型规则 + 字段白名单，失败统一 `INVALID_PARAM`/400。见 [HTTP JSON 入参规范](docs/specs/00-conventions.md#http-json-入参) |
| **依赖注入** | `Illuminate\Container\Container`（illuminate/container，零新包） | 全站唯一容器（`config/container.php`），控制器构造函数自动注入业务 Service；装配铁律见 [3.3](#33-webman-底座--laravel-风格业务逻辑规范) |
| **上游 HTTP** | `workerman/http-client` | 第三方登录换取 openid 等上游调用；在 Fiber 协程内以同步写法等待，不阻塞 Event Worker |

### 2.2 Webman 多进程拓扑（`config/process.php`）

同一仓库执行 `php start.php start`，按配置运行以下 5 类进程。进程数可经环境变量调整（留空用默认值，须为正整数）：HTTP `HTTP_WORKER_COUNT`（默认 4）、快/慢队列消费者 `QUEUE_FAST_CONSUMER_COUNT` / `QUEUE_SLOW_CONSUMER_COUNT`（默认各 1）；WS 与 Crontab 固定 1。

1. **HTTP Worker**：处理全部 REST API、本地 PG 事务、签发 RustFS 预签名链接与私有频道订阅签名。
2. **WebSocket Worker**：由 `webman/push` 单机进程校验订阅签名、维护在线连接，并通过回环 HTTP API 提供频道状态查询与事件发布。[实时通信规范](docs/specs/02-realtime.md)
3. **队列消费进程池**（双池隔离，详见 2.4）：`consumer_fast` 消费 `chat-realtime` 与 `notification-realtime`（WS 实时提醒）并预留 `push-high`（离线 Push，待后续推送里程碑）；`consumer_slow` 消费 `moderation-normal` / `cleanup-low` 做三方内容机审与废弃媒体清理（两进程池默认均需通过 `QUEUE_FAST_ENABLED` / `QUEUE_SLOW_ENABLED` 开启）。
4. **Crontab 定时进程**：每天 04:15 清理失效会话；每小时逐海先按默认 120 分钟恢复窗口增量恢复近期变更投影，再修剪保留每海最高 5000 分（超窗变更或丢池需运行 `php webman can:rebuild-pool [--sea=ID]`）。闪聊清理待 Chat 闪聊里程碑随功能一并接入，当前无空转定时任务。
5. **Monitor 文件监控进程**：开发期检测代码变更并热重载，`APP_ENV=production` 时关闭（见 7.2 部署约束与启动守卫）。

### 2.3 统一 Event 事件循环

全站统一使用 `Workerman\Events\Event`。HTTP Worker 使用原生 Fiber 承载请求，等待第三方登录上游时让出执行权。锁与外部 I/O 的约束见[跨模块工程契约](docs/specs/00-conventions.md#postgresql-行锁顺序)。

| 进程 | 职责 |
| --- | --- |
| `webman`（`HTTP_WORKER_COUNT`，默认 4） | HTTP 业务接口 |
| `plugin.webman.push.server`（1 进程） | WebSocket 长连接与回环推送 API |
| `consumer_fast`（`QUEUE_FAST_ENABLED` 默认关闭；`QUEUE_FAST_CONSUMER_COUNT` 默认 1） | 消费 `chat-realtime`、`notification-realtime` 发送实时提醒，预留 `push-high`（待后续离线推送里程碑） |
| `consumer_slow`（`QUEUE_SLOW_ENABLED` 默认关闭；`QUEUE_SLOW_CONSUMER_COUNT` 默认 1） | 独立消费 `moderation-normal` 和 `cleanup-low`，隔离慢 I/O |
| `crontab` / `monitor` | 定时任务与文件监控（Monitor 生产关闭） |

- 镜像内 `event.so` 须在 `sockets` 之后加载，并保留运行时所需的 libevent 库。镜像配置见 `docker/php/Dockerfile`。
- 禁用 Webman Session，请求态须放入复用前会清理的 `$request->context`。登录态由双 Token 承载。[Identity 会话规范](docs/specs/01-identity.md#3-站内双-token)
- Worker 的 `.env` 优先级、`APP_ENV=production` 启动守卫与生产 `APP_DEBUG` 设置见[部署约束](docs/specs/01-identity.md#72-部署约束)。

### 2.4 队列双层隔离策略（防队头阻塞）

`consumer_fast` 只扫描 `app/queue/redis/fast`，`consumer_slow` 只扫描 `app/queue/redis/slow`。同时隔离队列名与消费进程池。保持插件自带的 `consumer` 关闭，两个业务进程池按配置启用。消费者只做反序列化与委托，投递队列名须与消费类的 `$queue` 一致。

---

## 3. 项目目录结构与模块依赖规范

### 3.1 推荐目录结构

```text
fogport/
├── config/
│   ├── database.php             # PostgreSQL 连接配置
│   ├── redis.php                # 业务 Redis 默认连接（自动添加 fogport: 前缀）
│   ├── storage.php              # RustFS (S3) Endpoint / Bucket / CDN 域名配置
│   ├── push.php                 # APNs / FCM / 各安卓厂商通道配置（待建）
│   ├── process.php              # 进程声明与事件循环分派（含队列双进程池）
│   ├── event.php                # 模块间解耦事件监听注册
│   ├── bootstrap.php            # 启动引导注册（含 Database 引导，**不注册 Session**）
│   ├── exception.php            # 全局异常处理器注册
│   ├── static.php               # 静态文件服务配置（本项目 enable => false）
│   ├── route.php                # 聚合加载各模块路由
│   └── plugin/webman/
│       └── redis-queue/redis.php # 队列插件专用连接（fogport: 前缀）
├── app/
│   ├── bootstrap/
│   │   └── Database.php         # 注册 Capsule：查询构造器 / Eloquent / DB Facade
│   ├── command/                 # CLI：migrate / migrate:rollback / migrate:status
│   ├── exception/               # BusinessException / ErrorCode / 全局 Handler（统一 7.1 响应格式）
│   ├── middleware/              # TraceId / Auth / RateLimit（实例进程内复用，禁止保存请求态）
│   ├── model/
│   │   └── Model.php            # 唯一 Eloquent 基类（UUIDv7 主键约定），禁止放具体业务表模型
│   ├── process/                 # 自定义进程：Http（Fiber 协程包裹）/ Crontab / Monitor
│   ├── queue/redis/             # 异步队列消费入口（薄壳，仅反序列化并委托 Module Service）
│   │   ├── fast/
│   │   │   ├── ChatRealtimeConsumer.php         # 队列 chat-realtime（私聊 WS 提醒）
│   │   │   ├── NotificationRealtimeConsumer.php # 队列 notification-realtime（站内通知 WS 提醒）
│   │   │   └── PushConsumer.php                 # 队列 push-high（离线推送，待后续里程碑）
│   │   └── slow/
│   │       ├── ModerationConsumer.php  # 队列 moderation-normal（三方内容机审）
│   │       └── CleanupConsumer.php     # 队列 cleanup-low（RustFS 媒体清理）
│   ├── support/                 # 全局纯技术基础设施（禁止写业务逻辑）
│   │   ├── UuidV7.php           # UUIDv7 生成
│   │   ├── ApiResponse.php      # 统一成功响应封装（失败响应由 Exception Handler 生成）
│   │   ├── RateLimiter.php      # Redis 精确滑动窗口限流
│   │   ├── HmacSigner.php       # HMAC 签名
│   │   ├── Http/JsonInput.php   # HTTP JSON 严格边界：媒体类型 / 合法 JSON / 顶层对象 / 字段白名单
│   │   ├── Http/Validator.php   # 声明式校验（illuminate/validation）：严格类型规则 + 统一错误信封
│   │   ├── Storage/             # RustFsSigner：生成直传 Presigned URL 与访问 URL（待建）
│   │   └── Realtime/            # 私有频道推送与撤销通知
│   └── Modules/                 # 业务域（跨模块只能经 Facade + webman/event）
│       ├── Identity/            # [模块1] 第三方登录（微信/QQ）、双 Token 会话、真身资料、绑定与注销、出口脱敏 Presenter
│       │   ├── Controller/      # 账户、会话、分身与设备 HTTP 入口
│       │   ├── Service/         # TokenService / TicketStore / AuthService / AccountService
│       │   ├── Social/          # 微信 / QQ 上游网关：Provider + 传输层
│       │   ├── Model/ Presenter/ Facade/
│       │   └── routes.php       # 由 config/route.php 引入
│       ├── Safety/              # [模块2] 双向拉黑、敏感词初筛、举报与众包 Shadowban、多维封禁
│       ├── Can/                 # [模块3] 情绪之海、罐头/评论 CRUD、单帖匿名映射、捞罐算法、媒体直传
│       ├── Chat/                # [模块4] 私聊会话、seq 增量同步、亮真身状态机、闪聊撮合、私有频道鉴权
│       ├── Notification/        # [模块5] 站内通知、PushChannelInterface 及各厂商推送适配器
│       └── Admin/               # [模块6] 人工复核 Shadowban 队列、确认封号与解封、内容恢复
├── database/
│   ├── migrations/              # Phinx 迁移文件（PHP，非 SQL）
│   └── seeds/                   # 种子数据（dev_seas.php 为开发样例海；生产用 seas:seed --file 导入核准配置）
├── docker/php/                  # PHP 镜像定义（Dockerfile / php.ini；build context 为仓库根，见根 .dockerignore）
├── docs/specs/                  # 跨模块契约与模块规范
├── tests/
│   ├── bootstrap.php            # PHPUnit 引导（仅 autoload + .env，不启动内核）
│   ├── Unit/                    # 重点覆盖：AuthorPresenter 防掉马断言、捞罐算分、敏感词
│   └── Feature/                 # 重点覆盖：端到端核心业务闭环测试
├── compose.yaml                 # Compose 基线（app+postgres+redis；不发宿主端口，凭据走 ${VAR:?}）
├── compose.dev.yaml             # 开发叠加：bind mount + vendor 卷 + 127.0.0.1 调试端口
├── compose.prod.yaml            # 生产叠加：migrate 一次性服务先行，HTTP/WS 仅绑 127.0.0.1 供反代
├── AGENTS.md                    # AI 开发最小操作规范（入口/钩子/装配/测试/运维命令）
├── phinx.php                    # Phinx 迁移配置（与业务同一份 .env / 进程环境）
├── phpunit.xml                  # PHPUnit 配置（Unit / Feature 两个测试套件）
├── webman                       # webman 命令行入口
├── PROJECT_SPEC.md              # 本文档
└── composer.json

```

### 3.1.1 目录铁律（AI 与人工都必须遵守）

1. **禁止新建 `app/Shared/`**：该目录已废弃并删除。全局纯技术基础设施统一放 webman 默认目录 —— `app/support`（工具类）、`app/middleware`（中间件）、`app/exception`（异常与错误码）、`app/model`（唯一 Eloquent 基类）。
2. **业务代码只能放 `app/Modules/{Module}/`**：按模块划分 Controller / Service / Model / Presenter / Facade / DTO。
3. **两个 Redis 配置缺一不可**：`config/redis.php` 供业务代码使用（ZSET 捞罐池、去重 Set、限流）；`config/plugin/webman/redis-queue/redis.php` 仅供队列插件使用。二者不可互相替代或合并。
4. **`app/model/` 下只允许存在 `Model.php`**，具体业务表模型一律放各自模块的 `Model/` 子目录。

### 3.2 模块单向依赖矩阵（严禁循环依赖）

* **`Identity`**：最底层，不依赖其他业务模块。
* **`Safety`**：仅可依赖 `Identity`（读取用户 `trust_score`、执行账号封禁状态更新）。
* **`Can`**：可依赖 `Identity`（校验分身归属、调用脱敏渲染）、`Safety`（内容初筛、过滤双向拉黑）。
* **`Chat`**：可依赖 `Identity`、`Safety`、`Can`（通过罐头/评论 ID 反查底层目标用户与分身标识）。
* **`Notification`**：监听 `webman/event` 提交后事件（`can.commented` / `can.replied` / `can.liked`），只读 `Identity`（账号活跃状态及后续设备推送 Token）与 `Can` 的只读门面 `CanNotificationFacadeInterface`（批量校验来源可见性与双向拉黑，严禁反向依赖）。
* **反向联动**：按提交后事件契约处理（清单见 [00-conventions](docs/specs/00-conventions.md)）；拉黑授权由 Chat / Can 在锁内直查 Safety PG 真值（无派生镜像状态），踢线与捞罐池投影等联动走各自事件。

### 3.3 Webman 底座 + Laravel 风格业务逻辑规范

**运行框架是 Webman（Workerman，Event 常驻内存），业务层统一用 Laravel 风格组件**：路由、中间件、进程模型由 Webman 承载；数据访问、请求校验与依赖注入使用 illuminate 系列组件。后续模块一律遵循本节分层。

#### 3.3.1 组件对照表

| 关注点 | 运行底座 / Laravel 组件 | 约定 |
| --- | --- | --- |
| 运行框架 | Webman 2.x（Workerman Event 循环，常驻内存） | `app.controller_reuse=false`：控制器每请求经容器 `make()` 重建，请求态只存在于 `$request` |
| 数据访问 | `illuminate/database`（Eloquent + Query Builder） | 同模块内结合 Eloquent（`Model::query()` / 简单 `where`）、语义化可复用 Local Scopes 与参数化 Query Builder（允许复杂/批量场景使用并强制参数绑定，禁止拼接 SQL）；严禁跨模块直接读写他表；`lockForUpdate` / 唯一冲突捕获 / 主键分批删除等并发关键路径保持显式模型查询不封装进 Scope；`DB::transaction()` / `DB::afterCommit()` 与 `app\support\DbLock::advisoryXactLock()` 保留事务与咨询锁收口。细则见[数据访问约定](docs/specs/00-conventions.md#eloquent) |
| 数据库引导 | `app/bootstrap/Database.php`（Illuminate Capsule） | 各 Worker 启动时注册 Eloquent、DB Facade 与事件分发器；模型基类统一 UUIDv7 字符串主键与 `TIMESTAMPTZ` 时间格式 |
| 请求校验 | `illuminate/validation` | 控制器边界统一 `app\support\Http\Validator::validate() / validateJson()`：声明式规则 + 严格类型规则（`strict_int` / `strict_bool` / `no_ctrl` / `uuid36` 等）+ 字段白名单；失败统一抛 `BusinessException(INVALID_PARAM, 首条错误, 400)`；`validateJson` 先过 `JsonInput` 的严格 JSON 边界。规则集与用法见[HTTP JSON 入参规范](docs/specs/00-conventions.md#http-json-入参) |
| 依赖注入 | `Illuminate\Container\Container`（vendor 内置，零新包） | `config/container.php` 返回全站唯一容器实例（与 Database 引导的 Facade 根容器同实例）；控制器构造函数自动注入所需 Service，禁止手工 `new` Service 装配 |

迁移仍由 Phinx 负责，通过 `php webman migrate`、`migrate:rollback`、`migrate:status` 执行。数据访问边界与加锁约定见[跨模块工程契约](docs/specs/00-conventions.md)。

#### 3.3.2 常驻内存容器装配铁律

`config/container.php` 按两类生命周期装配，**新模块的 Service 必须归入其一**：

1. **`singleton`（无状态单例）**：只依赖 config、不含任何请求态的服务，进程生命周期内构建一次并复用。示例：`SocialVerifier`、`TokenService`、`BannedIdentityService`、`PersonaService`、`PushDeviceService`、`RealtimePusher`、`IdentityFacadeInterface`。
2. **`bind`（请求级绑定）**：每次解析构建新实例。凡满足任一条件必须走 `bind`：
   - 依赖按请求/操作获取 Redis 连接的组件（如 `TicketStore` 经延迟 `Closure` 在 `issue()`/`consume()` 现场解析 `Redis::connection()`，且在容器层保持每请求新建实例，不跨请求共享）；
   - 携带请求态、会话态或直接依赖上述服务。示例：`TicketStore`、`AuthService`、`AccountService`。

配套红线：

- 严禁把 `Redis::connection()` / DB 连接的返回值缓存进单例属性——连接属于请求上下文，缓存会绕过连接池归还，造成池耗尽；
- 严禁在单例 Service 中缓存 `userId` 等请求用户态（1.2 红线 2）；
- 单例 Service 只能依赖 config 与其他单例；需要请求级依赖的服务提升为 `bind`；
- 中间件与事件监听器实例进程内复用，只允许持有不可变依赖，请求期依赖一律经容器按需解析。

---

## 4. 核心业务规则与领域不变量（Domain Invariants）

AI 在实现任何功能时，必须严格保证以下 6 条核心业务规则成立：

### 规则 1：动作级真身/分身双轨与单帖身份锁定

* 用户有且仅有 1 个**真身（User）**，可创建多个常驻或一次性**分身（Persona）**。
* 发罐头、发评论、发起私聊、进入闪聊时，每次动作均可独立选择 `REAL` 或 `PERSONA`。
* **单帖身份隔离与锁定**：用户在同一罐头下首次发言/评论时，写入 `can_participants` 表，生成单帖唯一标识 `scoped_token = substr(hmac_sha256(secret, can_id . ':' . user_id), 0, 16)`。
* 同一用户在**同一个罐头**下多次回复，拥有相同的 `scoped_token`，前端可稳定识别“楼主”或“同一个匿名层主”。
* 同一用户在**不同罐头**下，`scoped_token` 完全不同，彻底切断跨帖追踪。
* Can 和 Chat 的分身关联只保存逻辑 `persona_id`。新发罐头、评论或选择会话分身时，通过 `IdentityFacade::assertAuthorAllowed()` 校验作者资格。展示时按 `persona_id` 经 `IdentityFacade::renderAuthorsBatch()` 批量读取 `personas`，由 `AuthorPresenter` 按白名单脱敏渲染。分身资料修改即时反映在历史内容中。软删除后历史内容仍展示删除前的名称、头像编码和情绪标签，且该分身不可用于新发言。账号注销级联清理分身后，历史内容显示「已注销用户」，头像编码和情绪标签为 `null`。



### 规则 2：反马太效应的“随机捞罐头”机制

* 树洞社区的核心目标是让**普通人的 0 回复新罐头优先被看见**。
* 每个“情绪之海”在 Redis 中维护候选池 `sea:pool:{sea_id}`（ZSET）：
* 新罐头入池分值：`score = unix_timestamp + 14400`（0 回复享有 4 小时加权红利）。
* 一旦收到回复：移除 4 小时红利，且每增加 1 条回复分值衰减 `1800` 秒（最多衰减 6 小时），主动把曝光让给其他 0 回复罐头。


* 捞罐头逻辑（详见[Can 规范](docs/specs/04-can.md#61-随机捞罐与-redis-候选池)）：按分数从池顶分批推进（最多 `candidate_batches=3` × `candidate_batch=200` 条扫描预算）→ 批内乱序并先在 PostgreSQL 批量复核海、公开性与双向拉黑 → 单次 Lua 原子 `SADD` 认领首个未捞候选进 `seen`（TTL 7 天）→ **认领后重读 PG 实况与该作者双向拉黑**（失效/命中拉黑时保留既有 `seen` 语义且不删公共池，顺延尝试本批剩余候选）→ 命中返回脱敏视图。

### 规则 3：隐私保护的“从匿名内容发起私聊”

* 客户端发起私聊时，**绝对不传对方 `user_id`**，只传 `{source_type: 'CAN'|'COMMENT', source_id, my_identity_mode, my_persona_id}`。
* 后端通过 `CanFacade::resolveAnonymousTarget()` 反查底层 `target_user_id` 与对方在该内容下的身份模式和分身标识，再校验 `SafetyFacade::isMutuallyBlocked()`，最后以确定性 `pair_key` 幂等创建或复用会话。会话对端未亮真身时只出站脱敏分身视图。

### 规则 4：基于 `seq` 的可靠 IM 与“分身转真身”状态机

* 每条会话维护单调递增的 `last_seq`。发消息时在一个 PG 事务内执行：
1. `UPDATE conversations SET last_seq = last_seq + 1, ... WHERE id = ? RETURNING last_seq`（利用行锁防并发序号冲突）。
2. 结合 `client_msg_id` 幂等写入 `messages` 表。
3. 事务提交后经 `chat-realtime` 异步投递（`RealtimePusher` 对回环发布不做在线探测，见[实时通信规范](docs/specs/02-realtime.md)）；离线 Push（`push-high`）待后续离线推送里程碑实现。
4. 客户端重连或弱网丢帧时，统一调 `GET /v1/conversations/{id}/messages?after_seq=N` 补齐。


* **亮真身状态机**：`conversation_members` 为双方各自记录 `identity_revealed (bool)`。支持**单向先亮真身**：A 点击亮真身后，单事务更新 `identity_revealed = true` 并写入一条 `SYSTEM_REVEAL` 系统消息，实时推送 `PEER_REVEALED` 帧给 B。聊天界面头像/昵称绑定到会话成员对象，一旦亮真身，历史消息视图立刻切换为真身并解锁主页入口。

### 规则 5：闪聊（即时匹配）

* 用户携带分身卡 + 情绪标签进入 `flash:queue:{tag}` 队列。
* 通过 Redis Lua 脚本原子弹出最早等待的候选人（剔除超过 30 秒的过期节点），后端校验非本人、非双向拉黑、对方 WS 在线后，直接创建 `source_type = 'FLASH_MATCH'` 的会话，通过 WS 同时通知双方进入聊天。

### 规则 6：穿透马甲拉黑与众包自动 Shadowban

* **穿透拉黑**：客户端只传 `{target_type: 'CAN'|'COMMENT'|'CONVERSATION', target_id}`，后端反查真实 `blocked_user_id` 写入 `user_blocks`。一旦拉黑，无论对方换多少个分身，双方在海列表、捞罐头、评论区、闪聊、私聊中均彻底隔离。
* **众包风控（罐头英雄机制）**：普通用户 `trust_score = 10`，有效举报率高的老用户可升至 `50`。同一内容累计举报权重 `>= 100` 时，自动触发 **Shadowban**：立刻从 Redis 捞罐池移除，数据库状态置为 `SHADOW_HIDDEN`（作者自己仍可见，但对其他所有人不可见），并进入人工复核列表。
* **锁屏脱敏推送**：凡涉及分身罐头回复或匿名私聊的离线 Push，严禁透出真实昵称或敏感原文，统一发送中性文案（如 `"你的树洞收到一条新回音"`）。

---

## 5. 核心数据库 Schema 清单（PostgreSQL）

业务实体 ID 采用 UUIDv7，时间字段统一为 `TIMESTAMPTZ`。下表汇总表归属及职责，Identity 的字段、约束和升级流程以迁移与模块规范为准。[Identity 数据模型](docs/specs/01-identity.md#2-数据模型)

| 所属模块 | 表名 | 核心字段与关键约束 |
| --- | --- | --- |
| **Identity** | `users` | 真身资料、账号状态、信任分与注册协议记录 |
| **Identity** | `user_social_identities` | 第三方身份与账号绑定 |
| **Identity** | `banned_identity_markers` | 跨注销保留的第三方身份封禁标记 |
| **Identity** | `personas` | 本人常驻与一次性分身 |
| **Identity** | `user_refresh_tokens` | 站内会话与 Refresh Token 轮换、吊销 |
| **Identity** | `user_push_devices` | 用户与推送设备按 `(device_id, vendor)` 及认证会话 `session_id` 关联（详见 Identity 规范） |
| **Can** | `seas` | `id (SMALLINT)`, `slug (UNIQUE)`, `name`, `warning_banner`, `allow_real_only`, `sort_order` |
| **Can** | `cans` | `id`, `sea_id`, `author_user_id`（跨模块逻辑标识，身份唯一来源见 can_participants）, `content`, `visibility (PUBLIC/PRIVATE/SHADOW_HIDDEN/DELETED)`, `allow_comment`, `show_guardian`, `reply_count`, `like_count`, `created_at`, `updated_at`；媒体直传接入时再迁移 `media_items` |
| **Can** | `can_participants` | `PK(can_id, user_id)`, `scoped_token (CHAR 16)`, `identity_mode`, `persona_id`；楼主由 `cans.author_user_id` 匹配推导，不落冗余标记 |
| **Can** | `comments` | `id`, `can_id`, `author_user_id`（复合外键 → can_participants，身份与帖同源）, `reply_to_id`（同罐自引用外键）, `content`, `status (1正常/2折叠/3删除)`, `created_at` |
| **Can** | `can_likes` | `PK(can_id, user_id)`, `created_at`；`can_id` 同模块外键指向 `cans` |
| **Chat** | `conversations` | `id`, `source_type (CAN/COMMENT/FLASH_MATCH/PROFILE)`, `source_id`, `pair_key (UNIQUE)`, `last_seq (BIGINT)`, `last_msg_preview`, `last_msg_at`；授权直查 Safety PG 真值，无本地状态列 |
| **Chat** | `conversation_members` | `PK(conversation_id, user_id)`, `initial_mode`, `persona_id`, `identity_revealed (bool)`, `revealed_at`, `last_read_seq (BIGINT)`, `pinned_at`, `archived_at`（本人偏好互斥 CHECK + 置顶部分索引；设置绝不写会话活动字段） |
| **Chat** | `messages` | `id`, `conversation_id`, `seq (BIGINT)`, `sender_user_id`, `msg_type (TEXT/IMAGE/VOICE/SYSTEM_REVEAL/SYSTEM_RECALL)`, `body (JSONB)`, `client_msg_id`, `recalled_at`, `recall_seq`（撤回成对标记，仅 TEXT/IMAGE 可撤回，撤回清空原文）；`UNIQUE(conversation_id, seq)`，`UNIQUE(conversation_id, sender_user_id, client_msg_id)` |
| **Safety** | `user_blocks` | `PK(blocker_user_id, blocked_user_id)`, `source_context`, `created_at` + 反向联合索引 |
| **Safety** | `reports` | `id`, `reporter_id`, `target_type`, `target_id`, `target_user_id`, `reason (YP/HARASSMENT/AD/PORN)`, `weight`, `status`, `created_at`；`UNIQUE(reporter_id, target_type, target_id)` |
| **Safety** | `banned_fingerprints` | `id`, `type (DEVICE_ID)`, `value_hash (UNIQUE)`, `reason`, `expires_at`；设备指纹由 Safety 管理，第三方身份封禁标记由 Identity 管理 |
| **Notification** | `notifications` | `id`, `user_id`, `type (CAN_COMMENTED/COMMENT_REPLIED/CAN_LIKED)`, `dedupe_key`, `payload (JSONB 白名单来源标识)`, `is_read`, `created_at`；`UNIQUE(user_id, dedupe_key)`，列表索引与未读部分索引 |

---

## 6. Redis 7 键空间设计规范

下表使用 Redis 中的完整键名。[Redis 键规范](docs/specs/00-conventions.md#redis-键)。限流键自固定窗口 `fogport:rl:{scene}:{key}` 切换为滑动窗口 `fogport:rl:sliding:{scene}:{key}` 后，首个窗口配额重新计数一次，旧 String 键按各自 TTL 自然过期。

| Key 格式 | 数据结构 | TTL | 用途说明 |
| --- | --- | --- | --- |
| `fogport:auth:ticket:{kind}:{nonce}` | String (JSON) | [Identity 票据](docs/specs/01-identity.md#4-一次性票据redis) | 第三方登录、注册、重新验证与注销的一次性票据 |
| `fogport:rl:sliding:{scene}:{key}` | ZSET | 滑动窗口 | 第三方登录、发帖、举报、闪聊分级限流（Member=每次请求的随机标识，Score=Redis TIME 的 Unix 毫秒；拒绝不占名额不续期） |
| `fogport:sea:pool:{sea_id}` | ZSET | 定时修剪 | 情绪之海捞罐池（Member=`can_id`，Score=`created Unix 秒 + 零回复红利 14400` 或 `-min(1800×reply_count, 21600)`，只收公开罐头） |
| `fogport:user:seen:{user_id}` | Set | 7 days | 记录用户已捞过的 `can_id` 去重；只有实际认领新罐时续期 |
| `fogport:flash:queue:{tag}` | ZSET | 实时清理 | 闪聊即时匹配等待池（Member=`user_id:persona_id`，Score=入队时间戳） |

---

## 7. API 与实时协议总览

### 7.1 统一响应格式

```json
{
  "code": 0,
  "message": "ok",
  "trace_id": "019a...",
  "data": {}
}
```

`trace_id` 由全局 `TraceIdMiddleware` 生成或透传。请求头 `X-Trace-Id` 须匹配 `[0-9A-Za-z._-]{8,64}`。HTTP 204 通过 `X-Trace-Id` 响应头返回，无匹配路由时返回同信封的 HTTP 404（`10004`）。请求体校验见 [HTTP JSON 入参规范](docs/specs/00-conventions.md#http-json-入参)。

### 7.2 REST API 清单（前缀 `/v1`）

下表保留已实现与规划中的路由。Identity 的输入、输出、鉴权与状态码见 [Identity 接口](docs/specs/01-identity.md#6-接口)。

| 模块 | Method & Path | 核心职责 |
| --- | --- | --- |
| **Auth** | `POST /auth/social/challenges` | 签发身份验证挑战 |
| **Auth** | `POST /auth/social/{provider}/login` | 第三方登录或领取注册票据 |
| **Auth** | `POST /auth/register` | 确认协议并注册 |
| **Auth** | `POST /auth/refresh` / `POST /auth/logout` / `POST /auth/logout-all` | 刷新 / 当前会话退出 / 全端退出 |
| **Auth** | `POST /auth/reauth/{provider}` | 绑定或注销前重新验证身份 |
| **Auth** | `POST /auth/deletion/requests` / `POST /auth/deletion/confirm` | 被封禁账号申请及确认注销 |
| **Identity** | `GET /me` / `PATCH /me` / `DELETE /me` | 获取 / 更新真身资料 / 注销 |
| **Identity** | `GET /me/identities` / `POST /me/identities/{provider}` | 列出已绑定平台 / 绑定新平台 |
| **Identity** | `GET/POST /personas`、`PATCH/DELETE /personas/{personaId}` | 本人分身卡列表与管理 |
| **Identity** | `PUT /devices/push-token` | 上报推送设备 |
| **Identity** | `GET /users/{userId}` | 查看指定用户的真身公开主页（校验双向拉黑；Safety 可用后开放） |
| **Can** | `GET /seas` | 获取情绪之海列表及各板块顶部雷区预警 |
| **Can** | `GET/POST /cans` | 按情绪海分页游标浏览罐头 / 发布新罐头（支持真身或分身） |
| **Can** | `POST /cans/pick` | **随机捞罐头**（消费 Redis 权重池 + 去重 + 过滤黑名单） |
| **Can** | `GET/DELETE /cans/{canId}` | 罐头详情 / 作者删除 |
| **Can** | `GET/POST /cans/{canId}/comments` | 评论列表 / 发表评论（自动处理单帖 `can_participants` 绑定） |
| **Can** | `GET /cans/{canId}/comments/{commentId}/context`、`GET /cans/{canId}/comments/context-page` | 评论精准定位（锚点前后各 radius 条 + 双向游标）与上下文单侧翻页 |
| **Can** | `GET /discovery/cans` | 跨海发现流：配置白名单海内 `latest` / `unanswered` 聚合（只读，不消耗捞罐名额） |
| **Can** | `POST/DELETE /cans/{canId}/like` | 共鸣点赞与取消 |
| **Can** | `GET /me/cans`、`GET /me/comments`、`GET /me/likes` | 个人中心：本人跨海发布的罐头、本人评论及当前共鸣列表（按本人登录态鉴权） |
| **Media** | `POST /media/presign` | 校验文件类型与大小限制，签发 RustFS 直传 Presigned URL |
| **Chat** | `POST /push/auth` | JWT 授权订阅本人私有频道 |
| **Chat** | `POST /conversations/from-content` | 从匿名罐头或评论发起私聊（不传目标用户 ID） |
| **Chat** | `GET /conversations` | 我的私聊会话列表（附带未读数与按 `revealed` 脱敏后的对方视图；`?folder=inbox|archive` 可选分区） |
| **Chat** | `GET /conversations/unread-count` | 未读汇总：`{total, unread_conversations, archived_unread}`（归档未读是 total 子集） |
| **Chat** | `GET /conversations/pinned` | 本人置顶会话独立分页列表 |
| **Chat** | `PATCH /conversations/{id}/preferences` | 本人会话置顶 / 归档（每次一个布尔字段，返回最终偏好状态） |
| **Chat** | `GET/POST /conversations/{id}/messages` | 按 `after_seq` 增量拉取消息 / 发送消息（幂等 `client_msg_id`） |
| **Chat** | `POST /conversations/{id}/messages/{seq}/recall` | 撤回本人图文消息（120 秒窗口，控制消息 SYSTEM_RECALL + 原行脱敏；写开关 `chat.recall_enabled` 默认关闭，关闭时新撤回 409、读端不受影响） |
| **Chat** | `POST /conversations/{id}/read` | 上报已读水位线 `last_read_seq` |
| **Chat** | `POST /conversations/{id}/reveal` | **单向亮出真身** |
| **Chat** | `POST/DELETE /flash-match` | 进入 / 取消闪聊匹配队列 |
| **Safety** | `POST /blocks/by-target` | 穿透马甲拉黑（仅传载体类型与 ID） |
| **Safety** | `GET/DELETE /blocks` | 拉黑列表（仅展示脱敏标签与时间，防反推）与解除拉黑 |
| **Safety** | `POST /reports` | 提交举报（累加权重，达阈值自动触发 Shadowban） |
| **Notification** | `GET /notifications`、`GET /notifications/unread-count`、`POST /notifications/read`、`POST /notifications/read-all` | 站内互动通知列表、分类未读数、单条/批量已读与全部已读 |
| **Admin** | `/admin/*`（独立鉴权中间件） | 人工审核 Shadowban 队列、确认封号与解封、恢复误报内容 |

### 7.3 WebSocket 协议

客户端连接 `/app/{PUSH_APP_KEY}`，使用 JWT 调用 `POST /v1/push/auth`，再订阅 `private-user-{user_id}`。鉴权成功按 Pusher 协议直接返回顶层 `auth`，失败沿用第 7.1 节的统一信封。业务事件载荷为 `{type, ts, data}`。协议、在线状态与会话撤销通知详见[实时通信规范](docs/specs/02-realtime.md)。
