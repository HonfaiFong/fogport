<?php

declare(strict_types=1);

namespace tests\Unit;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * 论证 Phinx 迁移配置（phinx.php）与业务数据库配置（config/database.php）
 * 在同一份进程环境 / .env 下指向同一个库（见 phinx.php 头注释）。
 *
 * 独立进程执行：两条读取路径各自完整走一遍 dotenv + env 读取，互不共享静态状态；
 * 测试体内注入的进程环境优先于任何 .env（.env 以 immutable 方式加载，不会覆盖已有值），
 * 因此本测试在有无 .env 的环境下行为一致。
 */
final class PhinxConfigTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testPhinxPointsAtTheSameDatabaseAsTheAppConfig(): void
    {
        $injected = [
            'DB_HOST' => 'pg-unit.example',
            'DB_PORT' => '5433',
            'DB_DATABASE' => 'fogport_unit',
            'DB_USERNAME' => 'fogport_unit_user',
            'DB_PASSWORD' => 'fogport_unit_pwd',
        ];
        foreach ($injected as $key => $value) {
            putenv("$key=$value");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        $phinx = require dirname(__DIR__, 2) . '/phinx.php';
        $app = require dirname(__DIR__, 2) . '/config/database.php';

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
}
