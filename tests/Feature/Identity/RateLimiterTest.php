<?php

namespace tests\Feature\Identity;

use Random\RandomException;
use app\support\RateLimiter;
use tests\Support\IdentityTestApp;

/**
 * 限流器（真实 Redis）：固定窗口计数、键前缀与过期。
 */
final class RateLimiterTest extends IdentityTestCase
{
    /** @throws RandomException */
    public function testAllowsUpToLimitWithinWindowThenBlocks(): void
    {
        $redis = IdentityTestApp::redis();
        $limiter = new RateLimiter($redis);
        $scene = 'test-' . bin2hex(random_bytes(4));

        for ($i = 1; $i <= 5; $i++) {
            $this->assertTrue($limiter->allow($scene, 'ip:10.0.0.1', 5, 60), "第 $i 次应放行");
        }
        $this->assertFalse($limiter->allow($scene, 'ip:10.0.0.1', 5, 60), '超过阈值必须拦截');
        $this->assertTrue($limiter->allow($scene, 'ip:10.0.0.2', 5, 60), '不同键互不影响');

        // 键只带一次 fogport: 前缀，并在窗口内过期
        $this->assertSame(1, (int) $redis->command('exists', ["rl:$scene:ip:10.0.0.1"]));
        $ttl = (int) $redis->command('ttl', ["rl:$scene:ip:10.0.0.1"]);
        $this->assertGreaterThan(0, $ttl);
        $this->assertLessThanOrEqual(60, $ttl);
    }
}
