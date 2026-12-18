# fogport

树洞型匿名社交后端（类「一罐」App），Webman + PostgreSQL + Redis 模块化单体。

新增接口、迁移、媒体依赖、闪聊心跳和离线推送配置见[接口增量与部署说明](docs/specs/13-delivery-contract.md)。

## 快速开始（本地开发）

```bash
# 1. 准备环境变量（compose 与应用共用这一份；.env 不提交）
cp .env.example .env      # 按需修改
# 启动前在 .env 设置至少 32 字节的随机 JWT_ACCESS_SECRET，可用 openssl rand -hex 32 生成。
# 启用 WebSocket 时设置独立随机的 PUSH_APP_KEY 与 PUSH_APP_SECRET。

# 2. 启动（首次会构建开发镜像 fogport-php:8.3-dev 并编译扩展；dev 叠加默认项目为 fogport-dev，显式 -f）
docker compose -p fogport-dev -f compose.yaml -f compose.dev.yaml up -d --build

# 3. 初始化板块（开发样例海，幂等）并执行迁移
docker compose -p fogport-dev -f compose.yaml -f compose.dev.yaml exec app php webman migrate
docker compose -p fogport-dev -f compose.yaml -f compose.dev.yaml exec app php webman seas:seed
```

访问 <http://127.0.0.1:8787/> 应返回 `404`（业务路由都在 `/v1` 下，根路径无内容，属正常）。

已实现的接口见 `docs/specs/01-identity.md`（第三方登录 / 注册 / 刷新 / 退出 / `/me` / 绑定 / 注销）。第三方平台默认关闭（`IDENTITY_WECHAT_ENABLED` / `IDENTITY_QQ_ENABLED`），未开启时对应入口返回 `404`。

**开发挂载说明**：dev 叠加默认采用隔离项目 `fogport-dev` 与独立镜像标签 `fogport-php:8.3-dev`（通过 Dockerfile `BUILD_ENV=dev` 构建，安装与 `dump-autoload` 均包含 dev 依赖），把仓库 bind mount 到 `/app`，并用 named volume `vendor:/app/vendor` 遮蔽宿主 vendor——全新 checkout 直接 up 即可启动（vendor 首次由 dev 镜像拷入）。改动 `composer.json` / `composer.lock` 后在开发容器内执行 `docker compose -p fogport-dev -f compose.yaml -f compose.dev.yaml exec app composer install --no-scripts`（**禁止常规执行 `down -v`**，`-v` 会连带删除 PostgreSQL / Redis 数据卷）。**Composer 安装钩子会覆盖入口文件**（若未使用 `--no-scripts`，webman-framework/console 的 Install 钩子会把上游骨架写回 `start.php`/`windows.php`/`webman`），本地误触后执行 `git restore --worktree -- start.php webman windows.php`。容器内 `/app/.env` 被占位空文件替换（`docker/php/env.empty`）：`.env` 的值已由 Compose 注入进程环境，与 postgres / redis 初始化共用同一组插值（宿主 shell 的覆盖对三者一致生效），避免「PG 用宿主值、应用用文件值」分叉；编辑 `.env` 后需重新 `up` 使插值生效。

## 生产部署

```bash
# 部署目录放生产 .env（不进 Git、不进镜像）。up 时 migrate 一次性服务先完成迁移，
# app 等 migrate 成功退出后才启动——迁移永远先于 Worker 接收流量，且只有一个执行者。
# 生产叠加显式固定 APP_ENV=production（优先级高于 .env 里的开发值）：启动守卫在
# 主进程 fork 之前校验，无效配置以非零退出；Monitor 自动关闭。
docker compose -f compose.yaml -f compose.prod.yaml up -d --build

# 首次部署导入正式板块：核准配置文件放在镜像构建上下文之外，只读挂载进一次性容器，
# --file 传容器内路径（开发样例不带 --file；直接执行会导入 dev 种子）：
docker compose -f compose.yaml -f compose.prod.yaml run --rm \
  -v /secure/path/seas.php:/seas.php:ro \
  migrate php webman seas:seed --file=/seas.php
```

- `APP_ENV=production` 触发启动守卫：空/占位密钥、开启的 `APP_DEBUG` 一律拒绝启动（`start.php` 在 fork 前预检、Worker bootstrap 与 CLI 复核三道同源校验），Monitor 自动关闭（见 `docs/specs/01-identity.md` 7.2）。
- 关键环境（`APP_ENV` / 密钥 / DB / Redis / WS 与队列开关）由三个服务共用的同一组 Compose 插值提供（`compose.yaml` 的 `x-app-env` 与 prod 叠加同步维护）；`env_file` 只兜底三方登录、RustFS 等低风险可选变量。含特殊字符的 Redis 密码经容器环境变量在运行时展开，不进入 shell 字符串。
- PostgreSQL / Redis 不发布宿主端口；HTTP/WS 只绑定 `127.0.0.1`，由部署机上的反向代理对公网服务（记得配 `TRUSTED_PROXIES`）。
- Compose **不会**自动加载 `compose.dev.yaml` / `compose.prod.yaml`（只有名为 `compose.override.yaml` 的文件会被隐式合并）——不要创建 override 文件，始终显式 `-f`。
- 进程数按需调整：`HTTP_WORKER_COUNT`（默认 4）、`QUEUE_FAST_CONSUMER_COUNT` / `QUEUE_SLOW_CONSUMER_COUNT`（默认各 1）。

**回退顺序（涉及 `20261207010000_modify_conversations_drop_status` 等删列迁移时必须按序执行）**：
先停新版本 Worker，用**包含该迁移文件**的镜像执行 `run --rm migrate php webman migrate:rollback -t 20261206010000` 恢复 `conversations.status` 列（`DEFAULT 'ACTIVE'` + CHECK，集成测试已验证恢复与重放），确认 `migrate:status` 已回到目标版本后，再启动旧版本应用。直接用旧镜像启动会因缺迁移文件无法回滚。

## 目录结构

```
app/
├── Modules/          # 业务模块：Identity / Safety / Can / Chat / Notification
│                     # 模块间只通过 Facade 通信，禁止跨模块读写他人表
├── bootstrap/        # 进程启动引导（Database 注册查询构造器与 Eloquent）
├── command/          # webman 命令行命令
├── model/            # Eloquent 模型基类
├── process/          # 自定义进程：Http / Crontab / Monitor
├── queue/redis/      # 异步队列消费者（fast / slow 双进程池）
└── support/          # 通用工具（UuidV7 等）

database/
├── migrations/       # Phinx 迁移文件
└── seeds/            # 种子数据（dev_seas.php 开发样例海；生产用 seas:seed --file 导入核准配置）

config/               # webman 配置（database / redis / storage / process / event 等）
docker/php/           # PHP 镜像定义（build context 为仓库根，排除规则见根 .dockerignore）
compose.yaml          # Compose 基线（不发宿主端口，凭据必填）
compose.dev.yaml      # 开发叠加：bind mount + vendor 卷 + 127.0.0.1 调试端口
compose.prod.yaml     # 生产叠加：migrate 一次性服务 + 反代回环端口
phinx.php             # Phinx 迁移配置（与应用同一份环境来源，见 tests/Unit/PhinxConfigTest.php）
```

## 数据库迁移

使用 Phinx（[webman 官方推荐方案](https://webman.workerman.net/doc/zh-cn/db/migration.html)），已封装为 webman 命令：

```bash
# 开发：
docker compose -p fogport-dev -f compose.yaml -f compose.dev.yaml exec app php webman migrate                      # 执行全部未执行迁移
docker compose -p fogport-dev -f compose.yaml -f compose.dev.yaml exec app php webman migrate -t 20261121010000    # 迁移到指定版本
docker compose -p fogport-dev -f compose.yaml -f compose.dev.yaml exec app php webman migrate:rollback             # 回滚最近一批
docker compose -p fogport-dev -f compose.yaml -f compose.dev.yaml exec app php webman migrate:rollback -t 0        # 回滚全部
docker compose -p fogport-dev -f compose.yaml -f compose.dev.yaml exec app php webman migrate:status               # 查看状态
# 生产（镜像内已含 CLI 运行依赖；migrate 服务在每次 up 时先行执行）：
docker compose -f compose.yaml -f compose.prod.yaml run --rm migrate php webman migrate:status
```

**注意**：迁移文件一经合并不得修改，变更需新建迁移文件。

命名规范：

| 操作 | 命名 |
| --- | --- |
| 建表 | `{time}_create_{表名}` |
| 改表 | `{time}_modify_{表名}_{项}` |
| 删表 | `{time}_delete_{表名}_{项}` |
| 填充 | `{time}_fill_{表名}_{项}` |

类名需与文件名的驼峰形式一致（如 `20261121010000_create_users.php` → `class CreateUsers`），否则 Phinx 找不到类。

## 进程模型

`php start.php start` 拉起 5 类进程（队列消费拆为双进程池），统一使用 Event 事件循环。进程数可经环境变量调整：HTTP `HTTP_WORKER_COUNT`（默认 4）、快/慢消费者 `QUEUE_FAST_CONSUMER_COUNT` / `QUEUE_SLOW_CONSUMER_COUNT`（默认各 1）；WS 与 Crontab 固定 1：

| 进程 | 事件循环 | 职责 |
| --- | --- | --- |
| `webman` | event (libevent) | 主 HTTP 服务，高频 CRUD |
| `plugin.webman.push.server` | event | 单进程 WS 长连接（8788），内部 HTTP 推送接口仅绑定回环地址 |
| `consumer_fast` | event | 消费 `chat-realtime` 与 `notification-realtime`（WS 实时提醒），按配置消费 `push-high`（离线推送，默认关闭）；默认需开启 `QUEUE_FAST_ENABLED=true` |
| `consumer_slow` | event | 消费 `moderation-normal` / `cleanup-low` 队列：三方内容机审、RustFS 媒体清理 |
| `crontab` | event | 定时清理失效会话、修剪捞罐池 |
| `monitor` | event | 开发期文件热重载（`APP_ENV=production` 自动关闭） |

## 技术要点

- **运行框架**：Webman（Workerman，Event 常驻内存）；业务层统一 Laravel 风格，见 `PROJECT_SPEC.md` 3.3
- **ORM**：`illuminate/database`（Laravel 风格），在 `app/bootstrap/Database.php` 启动；同模块内结合 Eloquent、语义化可复用 Local Scope 与参数化 Query Builder（禁止拼接 SQL 与跨模块直接查表），详见 [docs/specs/00-conventions.md](docs/specs/00-conventions.md#eloquent)
- **请求校验**：`illuminate/validation` 声明式验证器，统一入口 `app/support/Http/Validator.php`（严格类型规则 + 字段白名单）
- **依赖注入**：`Illuminate\Container\Container` 全站唯一容器（`config/container.php`），控制器构造函数自动注入；无状态单例 `singleton`，请求级 `bind`
- **主键**：UUIDv7，应用层生成（`app/support/UuidV7.php`），防枚举泄漏
- **对象存储**：RustFS（S3 兼容），由独立设备提供，连接参数见 `.env` 的 `RUSTFS_*`
- **迁移**：Phinx；**ORM**：illuminate —— 两者独立，互不干扰

## HTTP 受信代理

Webman 直连时留空 `TRUSTED_PROXIES`。使用反代时，只填应用实际看到的最后一层代理 IP 或受控 CIDR，多个地址用逗号分隔。宿主机端口绑定到 127.0.0.1 时，容器看到的对端也可能是网桥网关。确保只有可信服务能通过该入口访问应用。更新环境变量后重建应用容器使配置生效。

在宿主机 Nginx 的 HTTP API location 内设置以下指令，端口随 APP_HTTP_PORT 调整。保留现有 TLS 和 WebSocket 配置。

```nginx
proxy_pass http://127.0.0.1:8787;
proxy_set_header Host $host;
proxy_set_header X-Forwarded-Proto $scheme;
proxy_set_header X-Forwarded-For $remote_addr;
```

接入 CDN 时，在 Nginx 启用 Real IP 模块，使用 `set_real_ip_from` 逐项指定 CDN 官方回源网段，按提供商约定选择 `real_ip_header`，多跳 XFF 链按实际信任边界配置 `real_ip_recursive on`，并限制源站直连。只向 Webman 发送核实后的单个地址。客户端 VPN 的出口地址仍是可见来源。

在隔离环境从两个来源请求登录挑战，检查 Redis 的 `fogport:rl:sliding:identity.challenge:ip:{地址}`。应有两个独立计数，伪造 XFF 不应改变计数归属。若只出现代理地址，检查白名单与转发头是否为空、多值或非法。升级旧开发环境时替换原代理变量，旧限流键按 TTL 自然过期。
