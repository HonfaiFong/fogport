<?php

namespace tests\Feature\Identity;

use app\Modules\Identity\Service\TokenService;
use app\process\Crontab;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use tests\Support\InterceptLogs;

/**
 * 失效会话清理（TokenService::pruneStaleSessions）。
 *
 * 单机 Crontab 每天 04:15 直接调用（app/process/Crontab.php），同库单活调度、
 * 无分布式锁；按批独立提交，重复执行幂等，因此本文件只覆盖保留边界与批推进。
 */
final class SessionCleanupTest extends IdentityTestCase
{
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

    public function testCrontabSessionCleanupSanitizesExceptionLogs(): void
    {
        $userId = $this->registerVia()['user']['id'];
        $this->createSession($userId, CarbonImmutable::now()->subDays(2));

        $logs = InterceptLogs::default();
        $logs->reset();

        $deleted = Crontab::runSessionCleanup();
        $this->assertSame(1, $deleted);
        $this->assertTrue($logs->hasInfoThatContains('session cleanup completed'));

        $logs->reset();
        $failed = Crontab::runSessionCleanup(static function (): int {
            throw new RuntimeException('postgres://fogport:secret-password@db:5432/fogport');
        });
        $this->assertNull($failed);
        $this->assertTrue($logs->hasErrorThatContains('session cleanup failed'));
        $records = $logs->getRecords();
        $this->assertCount(1, $records);
        $payload = is_object($records[0]) && method_exists($records[0], 'toArray') ? $records[0]->toArray() : $records[0];
        $this->assertSame(['exception' => RuntimeException::class], $payload['context']);
        $this->assertStringNotContainsString('secret-password', (string) json_encode($payload, JSON_UNESCAPED_UNICODE));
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
