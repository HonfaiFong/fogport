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
            'push_app_secret' => 'push-secret-0123456789abcdef012345',
            'wechat_enabled' => false,
            'wechat_app_id' => '',
            'wechat_app_secret' => '',
            'qq_enabled' => false,
            'qq_app_id' => '',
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

        $config['push_app_key'] = 'change_me_app_secret_32bytes';
        $config['push_app_secret'] = 'short-secret';
        $violations = ProductionGuard::violations($config);
        self::assertContains('启用 WS 时 PUSH_APP_KEY 仍是开发占位值，必须替换为强随机值', $violations);
        self::assertContains('启用 WS 时 PUSH_APP_SECRET 长度不足 32 字节', $violations);

        $config['push_app_key'] = 'prod-push-key';
        $config['push_app_secret'] = 'fogport_dev_secret';
        $violations = ProductionGuard::violations($config);
        self::assertContains('启用 WS 时 PUSH_APP_SECRET 仍是开发占位值，必须替换为强随机值', $violations);

        $config['ws_enabled'] = false;
        self::assertSame([], ProductionGuard::violations($config));
    }

    public function testSocialCredentialsRequiredWhenProviderEnabled(): void
    {
        $config = $this->validConfig();
        $config['wechat_enabled'] = true;
        $config['qq_enabled'] = true;

        $violations = ProductionGuard::violations($config);
        self::assertContains('启用微信登录时 WECHAT_APP_ID 不能为空', $violations);
        self::assertContains('启用微信登录时 WECHAT_APP_SECRET 不能为空', $violations);
        self::assertContains('启用 QQ 登录时 QQ_APP_ID 不能为空', $violations);

        $config['wechat_app_id'] = 'fogport_dev_secret';
        $config['wechat_app_secret'] = 'change_me_app_secret_32bytes';
        $config['qq_app_id'] = 'fogport_dev_pwd';
        $violations = ProductionGuard::violations($config);
        self::assertContains('启用微信登录时 WECHAT_APP_ID 仍是开发占位值，必须替换为强随机值', $violations);
        self::assertContains('启用微信登录时 WECHAT_APP_SECRET 仍是开发占位值，必须替换为强随机值', $violations);
        self::assertContains('启用 QQ 登录时 QQ_APP_ID 仍是开发占位值，必须替换为强随机值', $violations);

        $config['wechat_app_id'] = 'wx1234567890abcdef';
        $config['wechat_app_secret'] = 'wechat-app-secret-value';
        $config['qq_app_id'] = '102030405';
        self::assertSame([], ProductionGuard::violations($config));
    }

    public function testAllViolationsAreReportedAtOnce(): void
    {
        $config = $this->validConfig();
        $config['debug'] = true;
        $config['db_password'] = 'fogport_dev_pwd';

        self::assertCount(2, ProductionGuard::violations($config));
    }

    /**
     * app（start.php start）、reload（start.php reload）与 migrate（webman）在生产模式下的预检环境一致：
     * 同一组缺失 / 弱配置在三条入口均拒绝启动，且输出字段清单不含真实密钥。
     */
    public function testStartReloadAndMigrateShareProductionPreflightEnvironment(): void
    {
        $repoRoot = dirname(__DIR__, 3);
        $sandbox = sys_get_temp_dir() . '/fogport-guard-sandbox-' . bin2hex(random_bytes(6));
        if (!mkdir($sandbox, 0777, true)) {
            self::fail("无法创建隔离测试目录: $sandbox");
        }

        try {
            foreach (['app', 'config', 'database', 'support', 'vendor'] as $dir) {
                if (!@symlink($repoRoot . '/' . $dir, $sandbox . '/' . $dir)) {
                    self::fail("无法链接目录 $dir 到隔离沙箱");
                }
            }
            copy($repoRoot . '/start.php', $sandbox . '/start.php');
            copy($repoRoot . '/webman', $sandbox . '/webman');

            $env = [
                'PATH' => (string) (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'),
                'APP_ENV' => 'production',
                'APP_DEBUG' => 'false',
                'JWT_ACCESS_SECRET' => self::SECRET,
                'SCOPED_TOKEN_SECRET' => self::SECRET,
                'IDENTITY_BAN_MARKER_SECRET' => self::SECRET,
                'SAFETY_FINGERPRINT_SECRET' => self::SECRET,
                'DB_PASSWORD' => 'strong-production-password',
                'REDIS_PASSWORD' => 'strong-production-password',
                'WS_ENABLED' => 'true',
                'PUSH_APP_KEY' => 'prod-push-key',
                'PUSH_APP_SECRET' => 'short-push-secret',
                'IDENTITY_WECHAT_ENABLED' => 'true',
                'WECHAT_APP_ID' => '',
                'WECHAT_APP_SECRET' => '',
                'IDENTITY_QQ_ENABLED' => 'true',
                'QQ_APP_ID' => '',
            ];

            foreach ([
                ['start.php', 'start'],
                ['start.php', 'reload'],
                ['webman', 'migrate:status'],
            ] as $args) {
                $process = proc_open(
                    [PHP_BINARY, ...$args],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    $sandbox,
                    $env,
                );
                self::assertIsResource($process);
                fclose($pipes[0]);
                $stdout = (string) stream_get_contents($pipes[1]);
                $stderr = (string) stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exitCode = proc_close($process);

                $combined = $stdout . "\n" . $stderr;
                $label = implode(' ', $args);
                self::assertNotSame(0, $exitCode, "$label 预检失败必须非零退出: $combined");
                self::assertStringContainsString('启用 WS 时 PUSH_APP_SECRET 长度不足 32 字节', $combined, $label);
                self::assertStringContainsString('启用微信登录时 WECHAT_APP_ID 不能为空', $combined, $label);
                self::assertStringContainsString('启用微信登录时 WECHAT_APP_SECRET 不能为空', $combined, $label);
                self::assertStringContainsString('启用 QQ 登录时 QQ_APP_ID 不能为空', $combined, $label);
                self::assertStringNotContainsString('short-push-secret', $combined, '异常输出不得包含配置原文');
            }

            // 合成 .env 覆盖进程环境变量：三条入口按 Mutable .env 加载后同样一致拒绝
            file_put_contents($sandbox . '/.env', implode("\n", [
                'APP_ENV=production',
                'APP_DEBUG=false',
                'JWT_ACCESS_SECRET=' . self::SECRET,
                'SCOPED_TOKEN_SECRET=' . self::SECRET,
                'IDENTITY_BAN_MARKER_SECRET=' . self::SECRET,
                'SAFETY_FINGERPRINT_SECRET=' . self::SECRET,
                'DB_PASSWORD=strong-production-password',
                'REDIS_PASSWORD=strong-production-password',
                'WS_ENABLED=true',
                'PUSH_APP_KEY=prod-push-key',
                'PUSH_APP_SECRET=change_me_app_secret_32bytes',
                'IDENTITY_WECHAT_ENABLED=false',
                'IDENTITY_QQ_ENABLED=true',
                'QQ_APP_ID=',
            ]) . "\n");
            $localProcessEnv = [
                'PATH' => (string) (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'),
                'APP_ENV' => 'local',
            ];
            foreach ([
                ['start.php', 'start'],
                ['start.php', 'reload'],
                ['webman', 'migrate:status'],
            ] as $args) {
                $process = proc_open(
                    [PHP_BINARY, ...$args],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    $sandbox,
                    $localProcessEnv,
                );
                self::assertIsResource($process);
                fclose($pipes[0]);
                $stdout = (string) stream_get_contents($pipes[1]);
                $stderr = (string) stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exitCode = proc_close($process);

                $combined = $stdout . "\n" . $stderr;
                $label = '.env ' . implode(' ', $args);
                self::assertNotSame(0, $exitCode, "$label 预检失败必须非零退出: $combined");
                self::assertStringContainsString('启用 WS 时 PUSH_APP_SECRET 仍是开发占位值', $combined, $label);
                self::assertStringContainsString('启用 QQ 登录时 QQ_APP_ID 不能为空', $combined, $label);
            }
        } finally {
            foreach (['.env', 'start.php', 'webman'] as $file) {
                if (is_file($sandbox . '/' . $file)) {
                    @unlink($sandbox . '/' . $file);
                }
            }
            foreach (['app', 'config', 'database', 'support', 'vendor'] as $dir) {
                if (is_link($sandbox . '/' . $dir)) {
                    @unlink($sandbox . '/' . $dir);
                }
            }
            @rmdir($sandbox);
        }
    }

    /** 独立进程先自动加载异常类再加载守卫，防止重复类定义回归 */
    #[RunInSeparateProcess]
    public function testExceptionClassLoadsWithoutRedeclareConflict(): void
    {
        self::assertTrue(class_exists(ProductionGuardException::class));
        self::assertTrue(class_exists(ProductionGuard::class));
    }
}
