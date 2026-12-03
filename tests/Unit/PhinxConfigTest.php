<?php

declare(strict_types=1);

namespace tests\Unit;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * 论证 Phinx 迁移配置（phinx.php）与业务数据库配置（config/database.php）
 * 指向同一个库：phinx.php 现在直接复用业务连接配置，字段值来自同一个 illuminate
 * env() 读值路径，哨兵转换（大小写 / 括号哨兵 / 成对引号）结构上不可能分叉。
 *
 * 对照测试在两个独立 PHP 进程分别读取实际配置文件，按两种真实入口顺序断言目标一致：
 * - Worker 顺序：Mutable 加载 .env → 读配置（phinx.php 内部还会做同一份 Mutable 重载，幂等）；
 * - CLI 顺序：webman 入口 Immutable 加载 .env → 应用配置 → phinx（Mutable 重载，同值）。
 * 注入的进程环境用于「无 .env 的部署」（此时双侧读取进程环境）；存在 .env 时双侧被
 * 同一份文件覆盖后仍然相等，相等性结论不受影响。
 *
 * 哨兵值断言直接针对 illuminate env()（两入口共用的唯一读值实现），覆盖旧自制实现
 * 会解析错误的值：大写 'NULL'、括号哨兵 '(null)'、成对字面引号。
 */
final class PhinxConfigTest extends TestCase
{
    private const array INJECTED = [
        'DB_HOST' => 'pg-unit.example',
        'DB_PORT' => '5433',
        'DB_DATABASE' => 'fogport_unit',
        'DB_USERNAME' => 'fogport_unit_user',
        'DB_PASSWORD' => 'fogport_unit_pwd',
    ];

    /**
     * 注入合成值。仅在不存在 .env 的环境（CI / 独立部署容器）生效：真实入口序列中
     * 「加载之后、读取之前」不会有人改写环境，而 PHPUnit 子进程还会序列化父进程的
     * 超全局，注入与 .env 共存时无法构造真实场景——有 .env 时双侧直接对照文件值。
     */
    private static function injectProcessEnv(): void
    {
        if (is_file(dirname(__DIR__, 2) . '/.env')) {
            return;
        }
        foreach (self::INJECTED as $key => $value) {
            putenv("$key=$value");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }

    /** @return array{phinx: array, app: array} */
    private static function resolveBoth(): array
    {
        return [
            'phinx' => require dirname(__DIR__, 2) . '/phinx.php',
            'app' => require dirname(__DIR__, 2) . '/config/database.php',
        ];
    }

    private static function assertSameDatabase(array $phinx, array $app): void
    {
        $dev = $phinx['environments']['dev'];
        $pgsql = $app['connections'][$app['default']];

        self::assertSame($pgsql['host'], $dev['host'], 'host 必须一致');
        self::assertSame($pgsql['port'], $dev['port'], 'port 必须一致');
        self::assertSame($pgsql['database'], $dev['name'], '库名必须一致');
        self::assertSame($pgsql['username'], $dev['user'], '用户必须一致');
        self::assertSame($pgsql['password'], $dev['pass'], '密码必须一致');
        self::assertSame($pgsql['schema'], $dev['schema'], 'schema 必须一致');
    }

    #[RunInSeparateProcess]
    public function testPhinxPointsAtTheSameDatabaseAsTheAppConfig(): void
    {
        // Worker 顺序：Mutable 加载 .env（与框架 bootstrap 一致），再读配置
        self::injectProcessEnv();
        if (is_file(dirname(__DIR__, 2) . '/.env') && class_exists(Dotenv\Dotenv::class)) {
            Dotenv\Dotenv::createUnsafeMutable(dirname(__DIR__, 2))->load();
        }
        ['phinx' => $phinx, 'app' => $app] = self::resolveBoth();
        self::assertSameDatabase($phinx, $app);
    }

    /**
     * CLI 顺序镜像真实序列：webman 入口 Immutable 加载 → bootstrap Mutable 加载 →
     * 应用配置读取 → phinx.php 的 Mutable 重载（同一份文件，幂等）。两次加载之间
     * 不会有人改写环境，注入值仅在无 .env 的部署（CI）生效。
     */
    #[RunInSeparateProcess]
    public function testCliOrderResolvesTheSameDatabase(): void
    {
        self::injectProcessEnv();
        if (is_file(dirname(__DIR__, 2) . '/.env') && class_exists(Dotenv\Dotenv::class)) {
            Dotenv\Dotenv::createUnsafeImmutable(dirname(__DIR__, 2))->safeLoad();
            Dotenv\Dotenv::createUnsafeMutable(dirname(__DIR__, 2))->load();
        }
        $app = require dirname(__DIR__, 2) . '/config/database.php';
        $phinx = require dirname(__DIR__, 2) . '/phinx.php';
        self::assertSameDatabase($phinx, $app);
    }

    /**
     * illuminate env() 是两入口唯一的读值实现，其哨兵转换即双方共同行为；
     * 以下值全部是旧自制转换实现会出错或保持字符串的输入。
     */
    #[RunInSeparateProcess]
    public function testSentinelAndQuotedValuesResolveLikeIlluminateEnv(): void
    {
        $injected = [
            'SENTINEL_UPPER' => 'NULL',
            'SENTINEL_PAREN' => '(null)',
            'SENTINEL_LOWER' => 'null',
            'SENTINEL_TRUE' => '(true)',
            'SENTINEL_QUOTED' => "'quoted-literal'",
            'SENTINEL_DQUOTED' => '"double-quoted"',
            'SENTINEL_PLAIN' => 'plain-db-name',
        ];
        foreach ($injected as $key => $value) {
            putenv("$key=$value");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        self::assertNull(env('SENTINEL_UPPER'), '大写 NULL 必须转换为 null');
        self::assertNull(env('SENTINEL_PAREN'), '括号哨兵 (null) 必须转换为 null');
        self::assertNull(env('SENTINEL_LOWER'));
        self::assertTrue(env('SENTINEL_TRUE'));
        self::assertSame('quoted-literal', env('SENTINEL_QUOTED'), '成对单引号被去除（字面量）');
        self::assertSame('double-quoted', env('SENTINEL_DQUOTED'), '成对双引号被去除');
        self::assertSame('plain-db-name', env('SENTINEL_PLAIN'));
    }

    /** 无 .env 干扰（注入进程环境）时，应用侧配置文件对哨兵值的实际解析与 env() 一致 */
    #[RunInSeparateProcess]
    public function testAppConfigResolvesSentinelsThroughTheSameEnvRead(): void
    {
        // 仅注入：本用例断言的是「读值实现」而非 dotenv 加载；.env 存在时跳过以避免文件覆盖注入
        if (is_file(dirname(__DIR__, 2) . '/.env')) {
            self::markTestSkipped('工作区存在 .env（Mutable 加载会覆盖注入值）；哨兵行为由上一用例经 env() 直接锁定');
        }
        $injected = self::INJECTED + ['DB_DATABASE' => 'NULL', 'DB_PASSWORD' => "(null)"];
        foreach ($injected as $key => $value) {
            putenv("$key=$value");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        $app = require dirname(__DIR__, 2) . '/config/database.php';
        self::assertNull($app['connections'][$app['default']]['database'], "'NULL' 经应用配置解析为 null");
        self::assertNull($app['connections'][$app['default']]['password'], "'(null)' 经应用配置解析为 null");
    }
}
