<?php

declare(strict_types=1);

namespace tests\Unit;

use app\support\HmacSigner;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class HmacSignerTest extends TestCase
{
    public function testSha256UsesHexHmac(): void
    {
        $key = str_repeat('a', 32);
        $this->assertSame(hash_hmac('sha256', 'qq:app:openid', $key), HmacSigner::sha256('qq:app:openid', $key));
    }

    public function testScopedTokenIsStableAndChangesAcrossPostsAndUsers(): void
    {
        $key = str_repeat('b', 32);
        $token = HmacSigner::scopedToken('can-1', 'user-1', $key);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $token);
        $this->assertSame(substr(hash_hmac('sha256', 'can-1:user-1', $key), 0, 16), $token);
        $this->assertSame($token, HmacSigner::scopedToken('can-1', 'user-1', $key));
        $this->assertNotSame($token, HmacSigner::scopedToken('can-2', 'user-1', $key));
        $this->assertNotSame($token, HmacSigner::scopedToken('can-1', 'user-2', $key));
    }

    public function testShortSecretIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        HmacSigner::sha256('payload', str_repeat('a', 31));
    }
}
