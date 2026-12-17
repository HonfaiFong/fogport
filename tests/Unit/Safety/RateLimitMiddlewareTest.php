<?php

declare(strict_types=1);

namespace tests\Unit\Safety;

use app\middleware\RateLimitMiddleware;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use tests\Support\HttpKernel;
use Webman\Config;
use InvalidArgumentException;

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

    public function testAllConfiguredScenesCanBeConstructed(): void
    {
        foreach (config('rate_limit') as $module => $rules) {
            foreach ($rules as $name => $rule) {
                $scene = "$module.$name";
                $middleware = new RateLimitMiddleware($scene);
                foreach (['by', 'limit', 'window'] as $field) {
                    $this->assertSame($rule[$field], (new ReflectionProperty($middleware, $field))->getValue($middleware), $scene);
                }
            }
        }
    }

    public function testMissingSceneFailsAtConstruction(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RateLimitMiddleware('safety.nonexistent');
    }

    public static function invalidRules(): array
    {
        return [
            ['by', 'usr'],
            ['limit', 0],
            ['window', -1],
            ['limit', '20'],
            ['window', 60.5],
            ['by', null],
        ];
    }

    #[DataProvider('invalidRules')]
    public function testInvalidRuleFailsAtConstruction(string $field, mixed $value): void
    {
        $cache = new ReflectionProperty(Config::class, 'flatCache');
        $original = $cache->getValue();
        $rule = config('rate_limit.safety.report');
        $rule[$field] = $value;
        try {
            $cache->setValue(null, ['rate_limit.safety.report' => $rule] + $original);
            $this->expectException(InvalidArgumentException::class);
            new RateLimitMiddleware('safety.report');
        } finally {
            $cache->setValue(null, $original);
        }
    }

    public static function nonArrayRules(): array
    {
        return [
            '字符串规则' => ['30/60'],
            '整数规则' => [30],
            '对象规则' => [new \stdClass()],
        ];
    }

    #[DataProvider('nonArrayRules')]
    public function testNonArrayRuleFailsAtConstruction(mixed $rule): void
    {
        $cache = new ReflectionProperty(Config::class, 'flatCache');
        $original = $cache->getValue();
        try {
            $cache->setValue(null, ['rate_limit.safety.report' => $rule] + $original);
            $this->expectException(InvalidArgumentException::class);
            new RateLimitMiddleware('safety.report');
        } finally {
            $cache->setValue(null, $original);
        }
    }

    private static function putenv(string $key, string $value): void
    {
        putenv("$key=$value");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
}
