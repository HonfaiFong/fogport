<?php

declare(strict_types=1);

namespace tests\Unit\Bootstrap;

use app\bootstrap\ProductionGuard;
use app\bootstrap\ProductionGuardException;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * 生产启动守卫的纯函数校验矩阵：密钥缺失 / 过短 / 开发占位、密码占位、
 * APP_DEBUG、WS 密钥联动，逐一验证拒绝与放行。
 */
final class ProductionGuardTest extends TestCase
{
    private const SECRET = 'unit-test-secret-0123456789abcdef0123456789abcd';

    private function validConfig(): array
    {
        return [
            'debug' => false,
            'jwt_secret' => self::SECRET,
            'scoped_token_secret' => self::SECRET,
            'ban_marker_secret' => self::SECRET,
            'fingerprint_secret' => self::SECRET,
            'db_password' => 'strong-production-password',
            'redis_password' => 'strong-production-password',
            'ws_enabled' => true,
            'push_app_key' => 'push-key',
            'push_app_secret' => 'push-secret',
        ];
    }

    public function testFullyConfiguredProductionPasses(): void
    {
        self::assertSame([], ProductionGuard::violations($this->validConfig()));
    }

    public function testDebugMustBeOff(): void
    {
        $config = $this->validConfig();
        $config['debug'] = true;

        self::assertSame(
            ['APP_DEBUG 必须为 false，生产不得向客户端透出异常原文'],
            ProductionGuard::violations($config),
        );
    }

    public function testSecretsMustExistMeetLengthAndRejectPlaceholders(): void
    {
        $config = $this->validConfig();

        $config['jwt_secret'] = '';
        self::assertContains('JWT_ACCESS_SECRET 不能为空（生产环境留空即拒绝启动）', ProductionGuard::violations($config));

        $config['jwt_secret'] = 'too-short';
        self::assertContains('JWT_ACCESS_SECRET 长度不足 32 字节', ProductionGuard::violations($config));

        $config['jwt_secret'] = 'change_me_app_secret_32bytes';
        self::assertContains('JWT_ACCESS_SECRET 仍是开发占位值，必须替换为强随机值', ProductionGuard::violations($config));

        $config['jwt_secret'] = self::SECRET;
        $config['scoped_token_secret'] = 'change_me_scoped_token_secret';
        self::assertContains('SCOPED_TOKEN_SECRET 仍是开发占位值，必须替换为强随机值', ProductionGuard::violations($config));

        $config['scoped_token_secret'] = self::SECRET;
        $config['ban_marker_secret'] = str_repeat('x', 31);
        self::assertContains('IDENTITY_BAN_MARKER_SECRET 长度不足 32 字节', ProductionGuard::violations($config));

        $config['ban_marker_secret'] = self::SECRET;
        $config['fingerprint_secret'] = '';
        self::assertContains('SAFETY_FINGERPRINT_SECRET 不能为空（生产环境留空即拒绝启动）', ProductionGuard::violations($config));
    }

    public function testPasswordsRejectEmptyAndPlaceholder(): void
    {
        $config = $this->validConfig();
        $config['db_password'] = 'fogport_dev_pwd';
        $config['redis_password'] = '';

        $violations = ProductionGuard::violations($config);

        self::assertContains('DB_PASSWORD 仍是开发占位值，必须替换为强随机值', $violations);
        self::assertContains('REDIS_PASSWORD 不能为空', $violations);
    }

    public function testPushCredentialsOnlyRequiredWhenWsEnabled(): void
    {
        $config = $this->validConfig();
        $config['push_app_key'] = '';
        $config['push_app_secret'] = '';

        $violations = ProductionGuard::violations($config);
        self::assertContains('启用 WS 时 PUSH_APP_KEY 不能为空', $violations);
        self::assertContains('启用 WS 时 PUSH_APP_SECRET 不能为空', $violations);

        $config['ws_enabled'] = false;
        self::assertSame([], ProductionGuard::violations($config));
    }

    public function testAllViolationsAreReportedAtOnce(): void
    {
        $config = $this->validConfig();
        $config['debug'] = true;
        $config['db_password'] = 'fogport_dev_pwd';

        self::assertCount(2, ProductionGuard::violations($config));
    }

    /** 独立进程先自动加载异常类再加载守卫，防止重复类定义回归 */
    #[RunInSeparateProcess]
    public function testExceptionClassLoadsWithoutRedeclareConflict(): void
    {
        self::assertTrue(class_exists(ProductionGuardException::class));
        self::assertTrue(class_exists(ProductionGuard::class));
    }
}
