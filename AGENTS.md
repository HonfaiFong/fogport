# Fogport AGENTS.md

后端是 **Webman 2.x（Workerman Event 常驻内存）+ 独立 Illuminate 组件 + PostgreSQL 16 + Redis 7** 的模块化单体。总纲见 [PROJECT_SPEC.md](PROJECT_SPEC.md)，跨模块契约见 [docs/specs/00-conventions.md](docs/specs/00-conventions.md)。本文件是 AI 开发的最小操作规范。

## 入口与生命周期

- 真实入口只有两个：`start.php`（Worker 进程树）与 `webman`（CLI：migrate / migrate:status / can:rebuild-pool / seas:seed）。`windows.php` 仅供 Windows。
- **Composer 安装钩子会覆盖入口**：webman-framework / webman/console 的 `Install.php` 在每次 `composer install|update` 后把上游骨架的 `start.php`、`windows.php`、`webman` 写回工作区（抹掉本地注释、`Config::load` 改 `Config::reload`）。本地重装依赖后执行：
  `git restore --worktree -- start.php webman windows.php`（CI 已有同样步骤；镜像构建用 `--no-scripts` 跳过钩子）。
- 常驻内存：进程启动时经 `config/bootstrap.php` 引导（ProductionGuard → Database），请求态只存在于 `$request`；`app.controller_reuse=false`，控制器每请求经容器 `make()` 重建。**禁止**在静态属性/单例缓存 userId 等请求态，禁止在单例里缓存 `Redis::connection()` / DB 连接。
- 容器装配只有两类（`config/container.php`，与 Facade 根容器同实例）：无状态 → `singleton`，按操作/请求取连接或含请求态（及依赖此类服务的上层）→ `bind`；标量依赖写显式闭包，全类依赖交给自动装配。

## 模块边界

- 模块间只走 `Facade` 接口 + 提交后事件（`webman/event`，`config/event.php` 注册），禁止跨模块 `use` 对方 Model 或读写对方表。依赖方向：Identity ← Safety ← {Can, Chat}。
- **同模块内**合理使用 Eloquent 的简单 `where` / 语义化可复用 Local Scope / Query Builder 与参数化查询（禁止拼接 SQL 与跨模块直接读写他表）；并发关键路径（行锁、唯一冲突捕获、主键分批删除）保持显式模型查询，不封装进 Scope，详见 [docs/specs/00-conventions.md](docs/specs/00-conventions.md#eloquent)。
- PostgreSQL 是唯一业务事实来源；Redis 只存派生索引与临时态：捞罐池 ZSET 可用 `php webman can:rebuild-pool [--sea=ID]` 从 PG 重建（单步确认丢回执时不保证旧池状态，需重跑收敛），Crontab 每小时仅按默认 120 分钟 `updated_at` 窗口增量恢复近期变更；`seen` Set、一次性票据与滑动限流仅在 Redis 按 TTL 淘汰，**不从 PG 或 ZSET 恢复**（丢失后 `seen` 去重清零、在途票据需重发起、限流重新计数）。

## 迁移与种子

- Phinx：`php webman migrate` / `migrate:rollback` / `migrate:status`；`phinx.php` 与 `config/database.php` 读同一份环境（有对照测试 `tests/Unit/PhinxConfigTest.php`）。**已合并迁移不改不删**，变更一律新建迁移。
- 已合并的历史迁移保持原样；新部署的板块初始化用 `php webman seas:seed`（幂等；id/slug 冲突时整体报错，从不覆盖现有数据）。默认种子是开发样例（`database/seeds/dev_seas.php`，id 9001+ / dev- 前缀），生产用 `--file=<运营配置>` 导入。

## 运行环境

```bash
# 开发（默认隔离项目 fogport-dev；显式 -f，compose 不会自动加载这些文件；compose.override.yaml 才会被隐式合并，勿建该文件）
cp .env.example .env
docker compose -p fogport-dev -f compose.yaml -f compose.dev.yaml up -d --build
docker compose -p fogport-dev -f compose.yaml -f compose.dev.yaml exec app php webman migrate

# 生产（保持默认项目 fogport 与原卷绑定；部署目录放生产 .env；PG/Redis 不发宿主端口；HTTP/WS 只绑 127.0.0.1 供反代）
docker compose -f compose.yaml -f compose.prod.yaml up -d --build   # migrate 一次性服务先行完成迁移，失败阻止 app
```

- 开发使用独立 dev 镜像标签 `fogport-php:8.3-dev`（`BUILD_ENV=dev`，含 phpunit 等 dev 依赖）与 named volume `vendor:/app/vendor`：全新 checkout 直接 up 可启动（vendor 从 dev 镜像拷入）；改依赖后在开发容器内执行 `docker compose -p fogport-dev -f compose.yaml -f compose.dev.yaml exec app composer install --no-scripts`（禁止常规执行 `down -v`，避免误删 DB/Redis 数据卷）。
- 生产：`app` 与 `migrate` 共用 `fogport-php:8.3`（`BUILD_ENV=prod`、`--no-dev`），PG 与 Redis 为 `restart: unless-stopped`；`APP_ENV=production` 触发启动守卫（拒绝空/占位密钥、APP_DEBUG、WS/三方登录无效凭据，并关闭 Monitor）；进程数 `HTTP_WORKER_COUNT`（默认 4）、`QUEUE_FAST_CONSUMER_COUNT` / `QUEUE_SLOW_CONSUMER_COUNT`（默认各 1，两消费者池默认 `false` 未开启）。
- 验收/测试一律用隔离的 Compose 项目与测试卷（`-p <隔离名>`），禁止触碰现有容器、卷与共享库。

## 测试

```bash
# 完整套件需真实 PG/Redis，只认 IDENTITY_TEST_DB_* / IDENTITY_TEST_REDIS_*（库名必须含 test），未配置时 Feature 整类跳过；
# 使用含 phpunit 的 dev 镜像与独立 vendor 卷避免 bind mount 遮蔽容器依赖，且固定隔离到 Redis DB 15：
docker build --build-arg BUILD_ENV=dev -t fogport-php:8.3-dev -f docker/php/Dockerfile .
docker volume create fogport-test-vendor
docker run --rm -v fogport-test-vendor:/v fogport-php:8.3-dev cp -a /app/vendor/. /v/
docker run --rm --network <隔离网络> \
  -e IDENTITY_TEST_DB_HOST=<pg> -e IDENTITY_TEST_DB_PORT=5432 \
  -e IDENTITY_TEST_DB_DATABASE=fogport_test -e IDENTITY_TEST_DB_USERNAME=<user> -e IDENTITY_TEST_DB_PASSWORD=<pwd> \
  -e IDENTITY_TEST_REDIS_HOST=<redis> -e IDENTITY_TEST_REDIS_PORT=6379 -e IDENTITY_TEST_REDIS_DB=15 \
  -v "$PWD:/app" -v fogport-test-vendor:/app/vendor -w /app fogport-php:8.3-dev vendor/bin/phpunit
# 验证结束仅清理自建的隔离测试卷/容器：docker volume rm fogport-test-vendor
```

## 改动纪律

- 不全量格式化无关文件；不批量重写 Scope 或历史文档；无关文件不动。
- 读到不确定的产品契约不加默认值、兜底或预测功能；有决定需求提出来，标注待决。
- 提交用中文 Conventional Commits，按独立契约小批次提交，每批可验证。
