<?php

namespace tests\Feature\Identity;

use Closure;
use JsonException;
use Random\RandomException;
use RedisException;
use RuntimeException;
use app\support\RateLimiter;
use Illuminate\Redis\Connections\Connection;
use tests\Support\IdentityTestApp;

/**
 * 限流器（真实 Redis）：滑动窗口配额、键前缀、窗口内外记录、逐个释放、TTL 续期规则与故障关断。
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
        $this->assertTrue($limiter->allow($scene, 'ip:10.0.0.1', 6, 60), '提高阈值立即恢复放行');

        // 键只带一次 fogport: 前缀、类型是 ZSET；拒绝不写入记录，成员数等于放行数；窗口内过期
        $bucket = "rl:sliding:$scene:ip:10.0.0.1";
        $this->assertSame(1, (int) $redis->command('exists', [$bucket]));
        $this->assertSame(6, (int) $redis->command('zCard', [$bucket]), '被拦截的那次不得占名额');
        $ttl = (int) $redis->command('ttl', [$bucket]);
        $this->assertGreaterThan(0, $ttl);
        $this->assertLessThanOrEqual(60, $ttl);
    }

    public function testRecordsInSameMillisecondOccupyQuotaIndependently(): void
    {
        $redis = IdentityTestApp::redis();
        $limiter = new RateLimiter($redis);
        $scene = 'test-' . bin2hex(random_bytes(4));
        $nowMs = self::redisNowMs($redis);

        // 同一 score（毫秒）写入两条记录：member 不同就各自占一个名额
        $redis->command('zAdd', ["rl:sliding:$scene:ip:10.2.0.1", $nowMs, 'member-a', $nowMs, 'member-b']);
        $this->assertFalse($limiter->allow($scene, 'ip:10.2.0.1', 2, 60), '同毫秒的记录不是同一条');
        $this->assertTrue($limiter->allow($scene, 'ip:10.2.0.2', 2, 60), '其他键不受影响');
    }

    public function testOnlyRecordsInsideWindowCount(): void
    {
        $redis = IdentityTestApp::redis();
        $limiter = new RateLimiter($redis);
        $scene = 'test-' . bin2hex(random_bytes(4));
        $nowMs = self::redisNowMs($redis);

        // 60 秒窗口：预置两条窗外记录（70 秒前，余量远大于执行耗时）与一条窗内记录（50 秒前）
        $redis->command('zAdd', [
            "rl:sliding:$scene:ip:10.3.0.1",
            $nowMs - 70_000, 'expired-a', $nowMs - 72_000, 'expired-b', $nowMs - 50_000, 'fresh',
        ]);
        $this->assertTrue($limiter->allow($scene, 'ip:10.3.0.1', 2, 60), '窗外记录被剪除，不占名额');
        $this->assertFalse($limiter->allow($scene, 'ip:10.3.0.1', 2, 60), '窗内记录继续占名额');
        $this->assertSame(2, (int) $redis->command('zCard', ["rl:sliding:$scene:ip:10.3.0.1"]), '剪除后只留窗内记录');
    }

    public function testSlidingOutRecordsFreeQuotaOneByOne(): void
    {
        $redis = IdentityTestApp::redis();
        $limiter = new RateLimiter($redis);
        $scene = 'test-' . bin2hex(random_bytes(4));
        $bucket = "rl:sliding:$scene:ip:10.4.0.1";
        $key = 'ip:10.4.0.1';

        for ($i = 1; $i <= 3; $i++) {
            $this->assertTrue($limiter->allow($scene, $key, 3, 60), "第 $i 次应放行");
        }
        $this->assertFalse($limiter->allow($scene, $key, 3, 60));

        // 把记录逐条改到窗外（余量 6 秒）：每滑出一条恰好释放一个名额，其余记录继续占位
        foreach ($redis->command('zRange', [$bucket, 0, -1]) as $i => $member) {
            $redis->command('zAdd', [$bucket, self::redisNowMs($redis) - 66_000, $member]);
            $this->assertTrue($limiter->allow($scene, $key, 3, 60), '第 ' . ($i + 1) . ' 条滑出后恢复放行');
            $this->assertFalse($limiter->allow($scene, $key, 3, 60), '一条记录只释放一个名额');
        }
    }

    public function testRejectionsKeepTtlWhileAllowedWritesRenewIt(): void
    {
        $redis = IdentityTestApp::redis();
        $limiter = new RateLimiter($redis);
        $scene = 'test-' . bin2hex(random_bytes(4));
        $bucket = "rl:sliding:$scene:ip:10.5.0.1";
        $key = 'ip:10.5.0.1';

        for ($i = 1; $i <= 2; $i++) {
            $this->assertTrue($limiter->allow($scene, $key, 2, 60), "第 $i 次应放行");
        }
        // 剩余时间预先缩短到 25 秒（明显短于窗口），全部用绝对到期时间做确定性对比
        $redis->command('pexpire', [$bucket, 25_000]);
        $expireBefore = (int) $redis->command('pexpiretime', [$bucket]);

        for ($i = 0; $i < 10; $i++) {
            $this->assertFalse($limiter->allow($scene, $key, 2, 60));
        }
        $this->assertSame($expireBefore, (int) $redis->command('pexpiretime', [$bucket]), '拒绝不得续期（绝对到期时间全等）');

        // 释放一个名额后放行：新写入把绝对到期时间后移且恢复完整窗口
        $oldest = $redis->command('zRange', [$bucket, 0, 0])[0];
        $redis->command('zAdd', [$bucket, self::redisNowMs($redis) - 66_000, $oldest]);
        $this->assertTrue($limiter->allow($scene, $key, 2, 60));
        $expireAfter = (int) $redis->command('pexpiretime', [$bucket]);
        $nowMs = self::redisNowMs($redis);
        $this->assertGreaterThan($expireBefore, $expireAfter, '放行的新写入把到期时间后移');
        $this->assertGreaterThanOrEqual($nowMs + 59_000, $expireAfter, '到期恢复为完整窗口');
        $this->assertLessThanOrEqual($nowMs + 60_000, $expireAfter);
    }

    public function testLegacyFixedWindowStringKeyIsIsolated(): void
    {
        $redis = IdentityTestApp::redis();
        $limiter = new RateLimiter($redis);
        $scene = 'test-' . bin2hex(random_bytes(4));
        $legacyBucket = "rl:$scene:ip:10.6.0.1";

        // 切流残留的旧固定窗口 String 键（高计数 + 自身 TTL）：新限流器不读它，只写 rl:sliding: 新键
        $redis->command('set', [$legacyBucket, '9999']);
        $redis->command('expire', [$legacyBucket, 3600]);
        $this->assertTrue($limiter->allow($scene, 'ip:10.6.0.1', 1, 60), '旧 String 计数不挤占新滑动窗口');
        $this->assertFalse($limiter->allow($scene, 'ip:10.6.0.1', 1, 60), '新窗口按新键独立计数');
        $this->assertSame('9999', (string) $redis->command('get', [$legacyBucket]), '旧键不被读写');
        $this->assertSame(1, (int) $redis->command('exists', ["rl:sliding:$scene:ip:10.6.0.1"]));
    }

    public function testUnexpectedScriptResultAndRedisFailureFailClosed(): void
    {
        $scene = 'test-' . bin2hex(random_bytes(4));
        $key = 'ip:10.7.0.1';

        // phpredis 连接失败会拿到 false：按异常上抛，绝不误放行，也不冒充 429
        try {
            (new RateLimiter(self::stubConnection(static fn (): false => false)))->allow($scene, $key, 1, 60);
            $this->fail('意外脚本返回必须抛异常');
        } catch (RuntimeException) {
            self::addToAssertionCount(1);
        }

        // 连接中断抛 RedisException：原样沿现有异常链路上抛，不吞掉
        try {
            (new RateLimiter(self::stubConnection(static function (): never {
                throw new RedisException('connection lost');
            })))->allow($scene, $key, 1, 60);
            $this->fail('Redis 故障必须上抛');
        } catch (RedisException) {
            self::addToAssertionCount(1);
        }
    }

    /**
     * @throws JsonException
     * @throws RandomException
     */
    public function testConcurrentConnectionsRaceForTheLastSlotAtomically(): void
    {
        $scene = 'test-' . bin2hex(random_bytes(4));
        $key = 'ip:10.8.0.1';
        // 主连接先占 2/3 配额，只留最后 1 个名额给 8 个独立连接的进程竞争
        $limiter = new RateLimiter(IdentityTestApp::redis());
        $this->assertTrue($limiter->allow($scene, $key, 3, 60));
        $this->assertTrue($limiter->allow($scene, $key, 3, 60));

        $job = ['scene' => $scene, 'key' => $key, 'limit' => 3, 'window' => 60];
        $worker = __DIR__ . '/fixtures/rate-limit-worker.php';
        $environment = getenv();
        $environment['IDENTITY_WORKER_START_AT'] = sprintf('%.6F', microtime(true) + 1.5);

        $processes = [];
        foreach (array_fill(0, 8, $job) as $input) {
            $environment['IDENTITY_WORKER_INPUT'] = json_encode($input, JSON_THROW_ON_ERROR);
            $processes[] = [proc_open(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($worker), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 4), $environment), $pipes];
        }

        $results = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "工作进程异常退出：$stderr");
            $results[] = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        }

        foreach ($results as $result) {
            $this->assertArrayNotHasKey('error', $result, '并发调用不能是未预期异常：' . json_encode($result));
        }
        $this->assertSame(1, count(array_filter($results, static fn (array $result): bool => $result['ok'])), '恰好 1 个进程拿到最后名额：' . json_encode($results));
        $this->assertSame(3, (int) IdentityTestApp::redis()->command('zCard', ["rl:sliding:$scene:$key"]));
    }

    /** Redis 服务端的 Unix 毫秒（与 Lua 内 TIME 同源），预置分数不依赖本机时钟 */
    private static function redisNowMs(Connection $redis): int
    {
        [$seconds, $microseconds] = $redis->command('time');

        return (int) $seconds * 1000 + intdiv((int) $microseconds, 1000);
    }

    /** eval 返回指定结果的最小连接替身（限流器只经 eval 与 Redis 交互） */
    private static function stubConnection(mixed $scriptResult): Connection
    {
        return new class($scriptResult) extends Connection {
            public function __construct(private readonly mixed $scriptResult)
            {
                $this->name = 'rate-limiter-stub';
            }

            public function createSubscription($channels, Closure $callback, $method = 'subscribe'): void
            {
            }

            public function eval(mixed ...$arguments): mixed
            {
                return is_callable($this->scriptResult) ? ($this->scriptResult)(...$arguments) : $this->scriptResult;
            }
        };
    }
}
