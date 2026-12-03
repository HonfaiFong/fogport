<?php

/**
 * Phinx 数据库迁移配置（webman 官方推荐方案）。
 *
 * 连接字段直接复用 config/database.php（业务侧唯一连接定义）：
 * - 环境读取与业务 Worker 完全一致：有 .env 时用 vlucas/phpdotenv 以
 *   createUnsafeMutable 加载（.env 覆盖进程环境变量，见 docs/specs/01-identity.md 7.2）；
 * - 其后 require 业务连接配置，字段值来自 illuminate 的 env()——与 app、migrate
 *   是同一段代码的同一个读值路径，哨兵转换（'null' / '(null)' / 'NULL'、成对引号
 *   去除等）天然一致，不存在「迁移连 A 库、业务连 B 库」的可能
 *   （tests/Unit/PhinxConfigTest.php 在两个独立进程做双向对照）。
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

/** @var array{default: string, connections: array<string, array<string, mixed>>} $connections */
$connections = require __DIR__ . '/config/database.php';
$pgsql = $connections['connections'][$connections['default']];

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
            // 字段一一对应 config/database.php 的 pgsql 连接；host 为空时 Phinx 按 socket 连接
            'host' => $pgsql['host'],
            'name' => $pgsql['database'],
            'user' => $pgsql['username'],
            'pass' => $pgsql['password'],
            'port' => $pgsql['port'],
            'charset' => $pgsql['charset'],
            // 单库单 schema，与业务侧一致
            'schema' => $pgsql['schema'],
        ],
    ],
];
