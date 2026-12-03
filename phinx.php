<?php

/**
 * Phinx 数据库迁移配置（webman 官方推荐方案）。
 *
 * 环境读取优先级与业务 Worker 完全一致（见 docs/specs/01-identity.md 7.2）：
 * 1. 有 .env 时用 vlucas/phpdotenv 以 createUnsafeMutable 加载——.env 覆盖进程环境变量，
 *    与 webman 每个 Worker 启动时的行为相同；
 * 2. 之后统一从 $_ENV / $_SERVER 读值——这与业务侧 illuminate 的 env() 同源，
 *    保证「迁移连的库」与「业务连的库」一定是同一个（tests/Unit/PhinxConfigTest.php 有对照测试）。
 */

use Dotenv\Dotenv;

$envFile = __DIR__ . '/.env';
if (class_exists(Dotenv::class) && is_file($envFile)) {
    if (method_exists(Dotenv::class, 'createUnsafeMutable')) {
        Dotenv::createUnsafeMutable(__DIR__)->load();
    } else {
        Dotenv::createMutable(__DIR__)->load();
    }
}

$env = static function (string $key, $default = null) {
    return $_ENV[$key] ?? $_SERVER[$key] ?? $default;
};

return [
    'paths' => [
        'migrations' => 'database/migrations',
        'seeds' => 'database/seeds',
    ],
    'environments' => [
        'default_migration_table' => 'phinxlog',
        'default_environment' => 'dev',
        'dev' => [
            'adapter' => 'pgsql',
            'host' => $env('DB_HOST', '127.0.0.1'),
            'name' => $env('DB_DATABASE', 'fogport'),
            'user' => $env('DB_USERNAME', 'fogport'),
            'pass' => $env('DB_PASSWORD', ''),
            'port' => (int) $env('DB_PORT', 5432),
            'charset' => 'utf8',
            // 单库单 schema，与 config/database.php 一致
            'schema' => 'public',
        ],
    ],
];
