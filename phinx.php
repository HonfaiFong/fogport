<?php

/**
 * Phinx 数据库迁移配置（webman 官方推荐方案）。
 *
 * 环境读取优先级与业务 Worker 完全一致（见 docs/specs/01-identity.md 7.2）：
 * 1. 有 .env 时用 vlucas/phpdotenv 以 createUnsafeMutable 加载——.env 覆盖进程环境变量，
 *    与 webman 每个 Worker 启动时的行为相同；
 * 2. 之后统一从 $_ENV / $_SERVER 读值，并按 illuminate env() 的同一组字符串转换
 *    （'null' → null、'true' → true、'false' → false、'empty' → ''）归一化——
 *    与业务侧 config/database.php 的取值规则完全同源，保证「迁移连的库」与
 *    「业务连的库」一定是同一个（tests/Unit/PhinxConfigTest.php 有双向对照测试）。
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

/**
 * 与 illuminate 的 env() 相同的字符串转换规则（共享实现见 app/support/EnvValue.php）。
 * 未经转换的原始值（如字符串 'null'）会与应用侧解析出的 NULL 分叉。
 */
$env = static function (string $key, $default = null) {
    $raw = $_ENV[$key] ?? $_SERVER[$key] ?? null;
    if ($raw === null) {
        return $default;
    }

    return app\support\EnvValue::convert($raw);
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
