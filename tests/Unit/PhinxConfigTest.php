<?php

declare(strict_types=1);

namespace tests\Unit;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * 论证 Phinx 迁移配置（phinx.php）与业务数据库配置（config/database.php）
 * 在同一份进程环境 / .env 下指向同一个库（见 phinx.php 头注释）。
 *
 * 每个用例独立进程执行：两条读取路径各自完整走一遍 dotenv + env 读取，互不共享静态状态，
 * 并以两种加载顺序排除隐式依赖。注入的进程环境只用于「无 .env 的部署」（此时双侧读取
 * 进程环境）；当工作区存在 .env 时，Dotenv（Mutable，与 Worker 同语义）会覆盖注入值——
 * 双侧被同一份文件覆盖后仍然相等，相等性结论不受影响。哨兵字符串的转换规则单独由
 * EnvValueTest 与 illuminate 行为对照锁定。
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

    private static function injectProcessEnv(array $values = self::INJECTED): void
    {
        foreach ($values as $key => $value) {
            putenv("$key=$value");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }

    private static function assertSameDatabase(array $phinx, array $app): void
    {
        $dev = $phinx['environments']['dev'];
        $pgsql = $app['connections']['pgsql'];

        self::assertSame($pgsql['host'], $dev['host']);
        self::assertSame($pgsql['port'], $dev['port']);
        self::assertSame($pgsql['database'], $dev['name']);
        self::assertSame($pgsql['username'], $dev['user']);
        self::assertSame($pgsql['password'], $dev['pass']);
        self::assertSame('public', $dev['schema']);
        self::assertSame($pgsql['schema'], $dev['schema']);
    }

    #[RunInSeparateProcess]
    public function testPhinxPointsAtTheSameDatabaseAsTheAppConfig(): void
    {
        self::injectProcessEnv();
        $phinx = require dirname(__DIR__, 2) . '/phinx.php';
        $app = require dirname(__DIR__, 2) . '/config/database.php';
        self::assertSameDatabase($phinx, $app);
    }

    /** 反向加载顺序（CLI 真实序列）：webman 入口 Immutable 加载 .env → 应用配置 → Phinx Mutable 重载，结论一致 */
    #[RunInSeparateProcess]
    public function testAppConfigOrderDoesNotAffectTheSameDatabaseConclusion(): void
    {
        // 与 webman CLI 入口一致：先 Immutable 加载 .env（不覆盖进程环境），再走配置
        if (class_exists(Dotenv\Dotenv::class) && is_file(dirname(__DIR__, 2) . '/.env')) {
            Dotenv\Dotenv::createUnsafeImmutable(dirname(__DIR__, 2))->safeLoad();
        }
        $app = require dirname(__DIR__, 2) . '/config/database.php';
        $phinx = require dirname(__DIR__, 2) . '/phinx.php';
        self::assertSameDatabase($phinx, $app);
    }

    /** 注入被 .env 覆盖后（有 .env 的工作区），双侧仍解析为同一份值 */
    #[RunInSeparateProcess]
    public function testDotenvOverrideKeepsBothSidesInSync(): void
    {
        self::injectProcessEnv();
        // 触发 phinx.php 的 Mutable .env 重载（与 Worker 同语义：.env 覆盖进程环境）
        require dirname(__DIR__, 2) . '/phinx.php';
        self::injectProcessEnv();

        $phinx = require dirname(__DIR__, 2) . '/phinx.php';
        $app = require dirname(__DIR__, 2) . '/config/database.php';
        self::assertSameDatabase($phinx, $app);
    }
}
