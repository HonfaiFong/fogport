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
        libpq-dev \
        libevent-dev \
        libssl-dev \
    && rm -rf /var/lib/apt/lists/*

# 内置扩展：PG 驱动 + 常驻内存进程必需（pcntl/sockets）+ bcmath
RUN docker-php-ext-install -j"$(nproc)" pdo_pgsql pgsql bcmath pcntl sockets \
    && rm -rf /usr/src/php*

# PECL 扩展：redis（业务数据与队列）、event（统一事件循环）
# 注意 1：libevent-dev 不可 purge，event.so 运行时动态链接 libevent_openssl/libevent_extra。
# 注意 2：event.so 依赖 sockets 扩展的 socket_ce 符号，必须让它的 ini 排在 sockets 之后，
#         否则报 "undefined symbol: socket_ce"（conf.d 按文件名排序加载）。
RUN pecl install redis \
    && pecl install event \
    && docker-php-ext-enable redis \
    && docker-php-ext-enable --ini-name zz-event.ini event \
    && rm -rf /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY php.ini /usr/local/etc/php/conf.d/zz-app.ini

WORKDIR /app

EXPOSE 8787 8788

CMD ["php", "start.php", "start"]