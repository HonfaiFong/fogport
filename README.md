# fogport

树洞型匿名社交后端（类「一罐」App），Webman + PostgreSQL + Redis 模块化单体。

## 快速开始

```bash
# 1. 准备环境变量
cp .env.example .env      # 按需修改；.env 不提交
# 启动前在 .env 设置至少 32 字节的随机 JWT_ACCESS_SECRET，可用 openssl rand -hex 32 生成。

# 启用 WebSocket 时设置独立随机的 PUSH_APP_KEY 与 PUSH_APP_SECRET。

# 2. 启动（首次会构建 PHP 镜像并编译扩展）
docker compose up -d --build

# 3. 执行数据库迁移
docker exec fogport-app php webman migrate
```

访问 <http://127.0.0.1:8787/> 应返回 `404`（业务路由都在 `/v1` 下，根路径无内容，属正常）。

已实现的接口见 `docs/specs/01-identity.md`（第三方登录 / 注册 / 刷新 / 退出 / `/me` / 绑定 / 注销）。第三方平台默认关闭（`IDENTITY_WECHAT_ENABLED` / `IDENTITY_QQ_ENABLED`），未开启时对应入口返回 `404`。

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
└── seeds/            # 种子数据

config/               # webman 配置（database / redis / storage / process / event 等）
docker/php/           # PHP 镜像定义
phinx.php             # Phinx 迁移配置（连接参数复用 .env）
```

## 数据库迁移

使用 Phinx（[webman 官方推荐方案](https://webman.workerman.net/doc/zh-cn/db/migration.html)），已封装为 webman 命令：

```bash
docker exec fogport-app php webman migrate                      # 执行全部未执行迁移
docker exec fogport-app php webman migrate -t 20261121010000    # 迁移到指定版本
docker exec fogport-app php webman migrate:rollback             # 回滚最近一批
docker exec fogport-app php webman migrate:rollback -t 0        # 回滚全部
docker exec fogport-app php webman migrate:status               # 查看状态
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

`php start.php start` 拉起 5 类进程（队列消费拆为双进程池），统一使用 Event 事件循环：

| 进程 | 事件循环 | 职责 |
| --- | --- | --- |
| `webman` | event (libevent) | 主 HTTP 服务，高频 CRUD |
| `plugin.webman.push.server` | event | 单进程 WS 长连接（8788），内部 HTTP 推送接口仅绑定回环地址 |
| `consumer_fast` | event | 消费 `push-high` 队列：离线推送，秒级送达 |
| `consumer_slow` | event | 消费 `moderation-normal` / `cleanup-low` 队列：三方内容机审、RustFS 媒体清理 |
| `crontab` | event | 定时修剪捞罐池、清理闪聊队列 |
| `monitor` | event | 开发期文件热重载 |

## 技术要点

- **运行框架**：Webman（Workerman，Event 常驻内存）；业务层统一 Laravel 风格，见 `PROJECT_SPEC.md` 3.3
- **ORM**：`illuminate/database`（Laravel 风格），查询构造器 `DB::table()`、Eloquent、`DB::transaction()`，在 `app/bootstrap/Database.php` 启动
- **请求校验**：`illuminate/validation` 声明式验证器，统一入口 `app/support/Http/Validator.php`（严格类型规则 + 字段白名单）
- **依赖注入**：`Illuminate\Container\Container` 全站唯一容器（`config/container.php`），控制器构造函数自动注入；无状态单例 `singleton`，请求级 `bind`
- **主键**：UUIDv7，应用层生成（`app/support/UuidV7.php`），防枚举泄漏
- **对象存储**：RustFS（S3 兼容），由独立设备提供，连接参数见 `.env` 的 `RUSTFS_*`
- **迁移**：Phinx；**ORM**：illuminate —— 两者独立，互不干扰
