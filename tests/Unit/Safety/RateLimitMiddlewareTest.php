<?php

declare(strict_types=1);

namespace tests\Unit\Safety;

use app\middleware\RateLimitMiddleware;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use tests\Support\HttpKernel;
use Webman\Config;
use InvalidArgumentException;

/**
 * RateLimitMiddleware 泛化契约：
 * - 既有 1~2 参调用（configGroup=identity / keyNamespace=auth）100% 向下兼容；
 * - Safety 场景从 config('safety.rate_limit.*') 取阈值，键前缀切到 safety；
 * - trusted_proxies 始终来自 config('identity.rate_limit.trusted_proxies')；
 * - 未配置的场景在装配阶段即抛异常。
 *
 * 进程内解析（process）依赖 Redis 与登录态，由 Feature 套件走真实路由覆盖；这里只测装配。
 */
final class RateLimitMiddlewareTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        self::putenv('JWT_ACCESS_SECRET', HttpKernel::JWT_SECRET);
        self::putenv('IDENTITY_BAN_MARKER_SECRET', HttpKernel::BAN_MARKER_SECRET);
        self::putenv('SAFETY_FINGERPRINT_SECRET', HttpKernel::FINGERPRINT_SECRET);
        Config::clear();
        Config::load(config_path(), ['route']);
    }

    public function testLegacyTwoArgConstructionKeepsIdentityConfigAndAuthNamespace(): void
    {
        $middleware = new RateLimitMiddleware('challenge', 'ip');

        $this->assertSame(30, self::prop($middleware, 'limit'));
        $this->assertSame(60, self::prop($middleware, 'window'));
        $this->assertSame('identity', self::prop($middleware, 'configGroup'));
        $this->assertSame('auth', self::prop($middleware, 'keyNamespace'));
        $this->assertSame(
            array_map('strval', (array) config('identity.rate_limit.trusted_proxies', [])),
            self::prop($middleware, 'trustedProxies'),
            '受信代理始终来自 identity 配置',
        );
    }

    public function testSafetySceneReadsSafetyConfigGroup(): void
    {
        $block = new RateLimitMiddleware('block', 'user', 'safety', 'safety');
        $report = new RateLimitMiddleware('report', 'user', 'safety', 'safety');

        $this->assertSame((int) config('safety.rate_limit.block.limit'), self::prop($block, 'limit'));
        $this->assertSame((int) config('safety.rate_limit.block.window'), self::prop($block, 'window'));
        $this->assertSame('safety', self::prop($block, 'keyNamespace'));
        $this->assertSame((int) config('safety.rate_limit.report.limit'), self::prop($report, 'limit'));
        // 跨配置组仍读取同一个代理列表
        $this->assertSame(self::prop($block, 'trustedProxies'), self::prop($report, 'trustedProxies'));
    }

    public function testMissingSceneFailsAtConstruction(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('safety.rate_limit.nonexistent 未配置');

        new RateLimitMiddleware('nonexistent', 'user', 'safety', 'safety');
    }

    public function testIdentitySceneFailsWithLegacyMessageShape(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('identity.rate_limit.nonexistent 未配置');

        new RateLimitMiddleware('nonexistent');
    }

    private static function prop(RateLimitMiddleware $middleware, string $name): mixed
    {
        return (new ReflectionProperty(RateLimitMiddleware::class, $name))->getValue($middleware);
    }

    private static function putenv(string $key, string $value): void
    {
        putenv("$key=$value");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
}
