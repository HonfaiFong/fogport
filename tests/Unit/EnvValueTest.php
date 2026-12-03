<?php

declare(strict_types=1);

namespace tests\Unit;

use app\support\EnvValue;
use PHPUnit\Framework\TestCase;

/**
 * illuminate env() 哨兵字符串转换的共享规则：Phinx CLI 与业务侧共用（app/support/EnvValue.php）。
 */
final class EnvValueTest extends TestCase
{
    public function testSentinelStringsConvertLikeIlluminateEnv(): void
    {
        self::assertNull(EnvValue::convert('null'));
        self::assertTrue(EnvValue::convert('true'));
        self::assertFalse(EnvValue::convert('false'));
        self::assertSame('', EnvValue::convert('empty'));
    }

    public function testPlainValuesPassThroughUnchanged(): void
    {
        self::assertSame('postgres', EnvValue::convert('postgres'));
        self::assertSame('5433', EnvValue::convert('5433'), '数字串保持字符串（类型转换由调用方负责）');
        self::assertSame('null-string', EnvValue::convert('null-string'));
        self::assertSame('p@ss\'wo"rd', EnvValue::convert('p@ss\'wo"rd'));
        self::assertNull(EnvValue::convert(null));
    }
}
