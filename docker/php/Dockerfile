FROM php:8.3-cli-bookworm

ENV TZ=Asia/Shanghai \
    COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_MEMORY_LIMIT=-1 \
    COMPOSER_PROCESS_TIMEOUT=1200

# 系统依赖：libpq 供 pdo_pgsql，libevent 供 ext-event
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git \
        unzip \
        procps \
        ffmpeg \
        util-linux \
        libpng-dev \
        libjpeg62-turbo-dev \
        libpq-dev \
        libevent-dev \
        libssl-dev \
    && rm -rf /var/lib/apt/lists/*

# 内置扩展：PG 驱动 + 常驻内存进程必需（pcntl/sockets）+ bcmath
RUN docker-php-ext-configure gd --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql pgsql bcmath pcntl sockets gd exif \
    && rm -rf /usr/src/php*

# PECL 扩展：redis（业务数据与队列）、event（统一事件循环）
# 注意 1：libevent-dev 不可 purge，event.so 运行时动态链接 libevent_openssl/libevent_extra。
# 注意 2：event.so 依赖 sockets 扩展的 socket_ce 符号，必须让它的 ini 排在 sockets 之后，
#         否则报 "undefined symbol: socket_ce"（conf.d 按文件名排序加载）。
RUN pecl install redis-6.3.0 \
    && pecl install event-4.0.2 \
    && docker-php-ext-enable redis \
    && docker-php-ext-enable --ini-name zz-event.ini event \
    && rm -rf /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-app.ini

WORKDIR /app

# 构建环境：prod（默认，仅运行依赖）或 dev（含 phpunit 等 require-dev 依赖）
ARG BUILD_ENV=prod

# 先装锁定版本的依赖，再拷贝应用代码：
# 1. composer.json/lock 不变时该层走构建缓存，依赖变更不触发整层代码拷贝；
# 2. --no-scripts 跳过 webman 的 post-package-install 钩子——这些钩子会把上游骨架的
#    start.php / windows.php / webman 写进镜像并覆盖仓库版本，入口文件一律以仓库为准
#    （本地开发执行 composer install 后若入口被改写，用 git restore --worktree -- start.php webman windows.php 恢复）；
# 3. prod（--no-dev）仍保留 webman/console（已在 require）：php webman migrate / migrate:status /
#    can:rebuild-pool / seas:seed 必须在生产镜像内可用；宿主 vendor 已被根 .dockerignore 排除，
#    镜像 vendor 完全来自本层，不依赖构建机状态；
# 4. 此时尚未拷入应用代码（composer.json 的 classmap 含 support/Setup.php），
#    autoload 留到应用代码就位后统一 dump。
COPY composer.json composer.lock ./
RUN case "$BUILD_ENV" in \
        dev) composer install --prefer-dist --no-interaction --no-progress --no-autoloader --no-scripts ;; \
        prod) composer install --no-dev --prefer-dist --no-interaction --no-progress --no-autoloader --no-scripts ;; \
        *) echo "Invalid BUILD_ENV=$BUILD_ENV (expected dev or prod)" >&2; exit 1 ;; \
    esac

# 应用代码与入口最后拷贝，覆盖依赖安装期间可能落下的任何文件；vendor 目录在 .dockerignore 中排除，
# 上一层的运行依赖原样保留。
COPY . .

RUN case "$BUILD_ENV" in \
        dev) composer dump-autoload --optimize ;; \
        prod) composer dump-autoload --optimize --no-dev ;; \
        *) echo "Invalid BUILD_ENV=$BUILD_ENV (expected dev or prod)" >&2; exit 1 ;; \
    esac

EXPOSE 8787 8788

CMD ["php", "start.php", "start"]
