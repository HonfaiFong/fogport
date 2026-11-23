<?php

/**
 * Redis 7 连接配置（仅供 webman/redis-queue 队列插件使用）。
 *
 * 与 config/redis.php（业务 Redis）是两套相互独立、不可合并的配置（PROJECT_SPEC.md 3.1.1）：
 * 本文件只服务队列的投递与消费，业务代码（捞罐池、WS 票据、限流、Pub/Sub 等）一律走 config/redis.php。
 * Key 统一带 fogport: 前缀，见 PROJECT_SPEC.md 第 6 节。
 */
return [
    'default' => [
        'host' => 'redis://' . env('REDIS_HOST', '127.0.0.1') . ':' . env('REDIS_PORT', '6379'),
        'options' => [
            'auth' => env('REDIS_PASSWORD', '') ?: null,
            'db' => (int) env('REDIS_DB', 0),
            'prefix' => env('REDIS_PREFIX', 'fogport:'),
            'max_attempts' => 5,
            'retry_seconds' => 5,
        ],
        // 连接池仅在 Swoole / Swow 驱动下生效，Event 驱动进程会忽略
        'pool' => [
            'max_connections' => 5,
            'min_connections' => 1,
            'wait_timeout' => 3,
            'idle_timeout' => 60,
            'heartbeat_interval' => 50,
        ],
    ],
];