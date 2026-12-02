<?php
/**
 * 业务 Redis 连接配置（与 webman/redis-queue 的队列连接相互独立）。
 *
 * 业务键统一使用 fogport: 前缀。
 */
return [
    'default' => [
        'host' => env('REDIS_HOST', '127.0.0.1'),
        'password' => env('REDIS_PASSWORD') ?: null,
        'port' => (int) env('REDIS_PORT', 6379),
        'database' => (int) env('REDIS_DB', 0),
        'options' => [
            // 全局键前缀，遵循 spec「所有 Redis Key 必须带 fogport: 前缀」
            'prefix' => 'fogport:',
        ],
        'pool' => [
            'max_connections' => 10,
            'min_connections' => 1,
            'wait_timeout' => 3,
            'idle_timeout' => 60,
            'heartbeat_interval' => 50,
        ],
    ],
];
