<?php

/**
 * illuminate/redis Connection 经 __call 转发 phpredis 命令（del/exists/ttl/expire 未在 Connection 上声明）。
 * @noinspection PhpPossiblePolymorphicInvocationInspection, PhpUndefinedMethodInspection
 */
namespace tests\Feature\Identity;

use app\Modules\Identity\Service\SessionCleanupService;
use app\Modules\Identity\Service\TokenService;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use tests\Support\IdentityTestApp;

final class SessionCleanupTest extends IdentityTestCase
{
    private const string LOCK_KEY = 'cron:lock:prune_sessions';
    private const array CLEANUP = [
        'batch_size' => 2,
        'revoked_retention_days' => 7,
        'expired_retention_days' => 1,
        'max_batches' => 50,
    ];

    public function testPrunesOnlySessionsPastEitherRetentionCutoff(): void
    {
        $session = $this->registerVia();
        $active = $this->sidOf($session);
        $userId = $session['user']['id'];
        $now = CarbonImmutable::now('Asia/Shanghai')->startOfSecond();
        $recentlyExpired = $this->createSession($userId, $now->subHours(12));
        $recentlyRevoked = $this->createSession($userId, $now->addDay(), $now->subDays(6));
        $exactlyExpired = $this->createSession($userId, $now->subDay());
        $exactlyRevoked = $this->createSession($userId, $now->addDay(), $now->subDays(7));
        $this->createSession($userId, $now->subDays(2));
        $this->createSession($userId, $now->addDay(), $now->subDays(8));
        $this->createSession($userId, $now->subDays(3), $now->subDays(9));

        $removed = CarbonImmutable::withTestNow($now, static fn () => TokenService::pruneStaleSessions(batchSize: 2));

        $this->assertSame(3, $removed);
        $this->assertEqualsCanonicalizing(
            [$active, $recentlyExpired, $recentlyRevoked, $exactlyExpired, $exactlyRevoked],
            DB::table('user_refresh_tokens')->pluck('id')->all(),
        );
    }

    public function testStopsAtMaxBatchesAndCanFinishOnTheNextRun(): void
    {
        $userId = $this->registerVia()['user']['id'];
        $expired = CarbonImmutable::now()->subDays(2);
        for ($i = 0; $i < 5; $i++) {
            $this->createSession($userId, $expired);
        }

        $this->assertSame(4, TokenService::pruneStaleSessions(batchSize: 2, maxBatches: 2));
        $this->assertSame(2, self::rowCount('user_refresh_tokens'));
        $this->assertSame(1, TokenService::pruneStaleSessions(batchSize: 2, maxBatches: 2));
        $this->assertSame(1, self::rowCount('user_refresh_tokens'));
    }

    public function testSkipsWhenAnotherRunHoldsTheLockAndReleasesItsOwnLock(): void
    {
        $userId = $this->registerVia()['user']['id'];
        $this->createSession($userId, CarbonImmutable::now()->subDays(2));
        $redis = IdentityTestApp::redis();
        $redis->set(self::LOCK_KEY, 'other-owner', 'EX', 600);

        try {
            $this->assertSame(0, SessionCleanupService::run($redis, self::CLEANUP));
            $this->assertSame(2, self::rowCount('user_refresh_tokens'));
            $this->assertSame('other-owner', $redis->get(self::LOCK_KEY));
            $redis->del(self::LOCK_KEY);

            $this->assertSame(1, SessionCleanupService::run($redis, self::CLEANUP));
            $this->assertSame(0, $redis->exists(self::LOCK_KEY));
        } finally {
            $redis->del(self::LOCK_KEY);
        }
    }

    public function testExpiredLockOwnerCannotDeleteTheSuccessorLock(): void
    {
        $userId = $this->registerVia()['user']['id'];
        $this->createSession($userId, CarbonImmutable::now()->subDays(2));
        $redis = IdentityTestApp::redis();
        $database = DB::connection();
        $originalDispatcher = $database->getEventDispatcher();
        $dispatcher = new Dispatcher();
        // 在批删除完成时模拟锁过期及另一实例接管，随后真实执行原持有者的 Lua 释放。
        $dispatcher->listen(QueryExecuted::class, function (QueryExecuted $event) use ($redis): void {
            // Eloquent 生成的是小写带引号的 `delete from "user_refresh_tokens" where "id" in (...)`，大小写不敏感匹配
            if (stripos($event->sql, 'delete from "user_refresh_tokens"') !== false) {
                $ttl = $redis->ttl(self::LOCK_KEY);
                $this->assertGreaterThan(0, $ttl);
                $this->assertLessThanOrEqual(600, $ttl);
                $redis->expire(self::LOCK_KEY, 0);
                $this->assertTrue($redis->set(self::LOCK_KEY, 'new-owner', 'EX', 600, 'NX'));
            }
        });
        $database->setEventDispatcher($dispatcher);

        try {
            $this->assertSame(1, SessionCleanupService::run($redis, self::CLEANUP));
            $this->assertSame('new-owner', $redis->get(self::LOCK_KEY));
        } finally {
            $database->setEventDispatcher($originalDispatcher);
            $redis->del(self::LOCK_KEY);
        }
    }

    #[DataProvider('invalidCleanupArguments')]
    public function testRejectsInvalidCleanupArguments(array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);
        TokenService::pruneStaleSessions(...$arguments);
    }

    public static function invalidCleanupArguments(): iterable
    {
        yield 'batch size' => [['batchSize' => 0]];
        yield 'revoked retention' => [['revokedRetentionDays' => -1]];
        yield 'expired retention' => [['expiredRetentionDays' => -1]];
        yield 'batch limit' => [['maxBatches' => 0]];
    }

    private function createSession(string $userId, CarbonImmutable $expiresAt, ?CarbonImmutable $revokedAt = null): string
    {
        $id = UuidV7::generate();
        DB::table('user_refresh_tokens')->insert([
            'id' => $id,
            'user_id' => $userId,
            'token_hash' => hash('sha256', $id),
            'expires_at' => $expiresAt->toIso8601String(),
            'revoked_at' => $revokedAt?->toIso8601String(),
            'created_at' => $expiresAt->subDays(30)->toIso8601String(),
        ]);

        return $id;
    }
}
