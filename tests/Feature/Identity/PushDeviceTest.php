<?php

declare(strict_types=1);

namespace tests\Feature\Identity;

use JsonException;
use app\exception\ErrorCode;
use app\Modules\Identity\Model\UserPushDevice;
use app\Modules\Identity\Service\TicketStore;
use app\Modules\Identity\Service\TokenService;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class PushDeviceTest extends IdentityTestCase
{
    public function testAtomicUpsertReassignsSameDeviceAndVendorWithoutEchoingToken(): void
    {
        $firstSession = $this->registerVia();
        $first = $firstSession['user']['id'];
        $firstSid = $this->sidOf($firstSession);
        $secondSession = $this->registerVia('wechat', 'bob');
        $second = $secondSession['user']['id'];
        $secondSid = $this->sidOf($secondSession);

        $this->assertSame(
            ['platform' => 'ios', 'vendor' => 'fcm', 'device_id' => 'handset'],
            $this->devices->upsert($first, $firstSid, 'ios', 'fcm', 'first-token', 'handset'),
        );
        $id = DB::table('user_push_devices')->value('id');
        DB::table('user_push_devices')->where('id', $id)->update(['updated_at' => '2020-01-01 00:00:00+00']);
        $this->devices->upsert($second, $secondSid, 'android', 'fcm', 'second-token', 'handset');
        $this->devices->upsert($second, $secondSid, 'android', 'fcm', 'rotated-token', 'handset');

        $this->assertSame([], $this->devices->listForUser($first));
        $this->assertSame([[
            'platform' => 'android', 'vendor' => 'fcm', 'push_token' => 'rotated-token', 'device_id' => 'handset',
        ]], $this->devices->listForUser($second));
        $record = UserPushDevice::query()->sole();
        $this->assertSame($id, $record->id);
        $this->assertSame($secondSid, $record->session_id);
        $this->assertInstanceOf(Carbon::class, $record->updated_at);
        $this->assertGreaterThan(strtotime('2020-01-01 UTC'), $record->updated_at->timestamp);

        $this->devices->upsert($second, $secondSid, 'android', 'honor', 'another-vendor', 'handset');
        $this->assertSame(2, self::rowCount('user_push_devices'));
    }

    public function testOnlySupportedPlatformVendorPairsAreAccepted(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $sid = $this->sidOf($session);
        foreach ([['ios', 'huawei'], ['android', 'apns'], ['android', 'unknown'], ['desktop', 'fcm'], ['IOS', 'apns']] as [$platform, $vendor]) {
            $this->assertBusinessError(
                fn () => $this->devices->upsert($userId, $sid, $platform, $vendor, 'token', 'handset'),
                ErrorCode::INVALID_PARAM, 400,
            );
        }
        $this->assertSame(0, self::rowCount('user_push_devices'));
        foreach (['ios' => ['apns', 'fcm'], 'android' => ['fcm', 'huawei', 'xiaomi', 'oppo', 'vivo', 'honor']] as $platform => $vendors) {
            foreach ($vendors as $vendor) {
                $this->devices->upsert($userId, $sid, $platform, $vendor, 'token', $platform);
            }
        }
        $this->assertCount(8, $this->devices->listForUser($userId));
    }

    public function testLegacyNullAndMismatchedSessionRowsAreExcludedUntilRebound(): void
    {
        $alice = $this->registerVia();
        $aliceId = $alice['user']['id'];
        $aliceSid = $this->sidOf($alice);
        $bob = $this->registerVia('wechat', 'bob');
        $bobSid = $this->sidOf($bob);

        $legacyId = UuidV7::generate();
        $mismatchId = UuidV7::generate();
        DB::table('user_push_devices')->insert([
            [
                'id' => $legacyId,
                'user_id' => $aliceId,
                'session_id' => null,
                'platform' => 'ios',
                'vendor' => 'apns',
                'push_token' => 'legacy-token',
                'device_id' => 'legacy-device',
                'updated_at' => '2026-12-01 00:00:00+00',
            ],
            [
                'id' => $mismatchId,
                'user_id' => $aliceId,
                'session_id' => $bobSid,
                'platform' => 'android',
                'vendor' => 'huawei',
                'push_token' => 'mismatch-token',
                'device_id' => 'mismatch-device',
                'updated_at' => '2026-12-01 00:00:00+00',
            ],
        ]);

        // 存量未绑定会话（session_id IS NULL）与跨用户脏会话绑定均不可投递
        $this->assertSame([], $this->devices->listForUser($aliceId));
        $this->assertSame([], $this->facade->getPushDevices($aliceId));

        // 存量行经有效会话重新上报后保留原行 id 并恢复投递
        $this->devices->upsert($aliceId, $aliceSid, 'ios', 'apns', 'rebound-token', 'legacy-device');
        $this->assertSame([[
            'platform' => 'ios', 'vendor' => 'apns', 'push_token' => 'rebound-token', 'device_id' => 'legacy-device',
        ]], $this->facade->getPushDevices($aliceId));
        $this->assertSame($aliceSid, DB::table('user_push_devices')->where('id', $legacyId)->value('session_id'));
    }

    public function testSingleLogoutAndLogoutAllUnbindOnlyAffectedSessions(): void
    {
        $first = $this->registerVia();
        $second = $this->loginVia();
        $userId = $first['user']['id'];
        $sid1 = $this->sidOf($first);
        $sid2 = $this->sidOf($second);

        $this->devices->upsert($userId, $sid1, 'ios', 'apns', 'token-1', 'device-1');
        $this->devices->upsert($userId, $sid2, 'android', 'fcm', 'token-2', 'device-2');

        // 单端退出只清理对应会话的设备绑定，另一活跃端保留可投递
        $this->tokens->revoke($userId, $sid1);
        $this->assertSame([[
            'platform' => 'android', 'vendor' => 'fcm', 'push_token' => 'token-2', 'device_id' => 'device-2',
        ]], $this->facade->getPushDevices($userId));
        $this->assertSame(1, self::rowCount('user_push_devices'));

        // 已吊销会话不得再绑定推送设备
        $this->assertBusinessError(
            fn () => $this->devices->upsert($userId, $sid1, 'ios', 'apns', 'stale-token', 'device-1'),
            ErrorCode::TOKEN_REVOKED,
            401,
        );

        // 另一活跃端再绑一台厂商通道，全端退出应全部清除
        $this->devices->upsert($userId, $sid2, 'android', 'honor', 'token-3', 'device-3');
        $this->assertCount(2, $this->facade->getPushDevices($userId));
        $this->tokens->revokeAll($userId);
        $this->assertSame([], $this->facade->getPushDevices($userId));
        $this->assertSame(0, self::rowCount('user_push_devices'));
    }

    public function testRefreshKeepsSessionStableAndSameDeviceSwitchSurvivesOldUserLogout(): void
    {
        $alice = $this->registerVia();
        $aliceId = $alice['user']['id'];
        $aliceSid = $this->sidOf($alice);

        $this->devices->upsert($aliceId, $aliceSid, 'ios', 'fcm', 'alice-token', 'shared-handset');
        $refreshed = $this->tokens->refresh($alice['refresh_token']);
        $this->assertSame($aliceSid, $this->tokens->parseAccessToken($refreshed->accessToken)[1]);
        $this->assertSame([[
            'platform' => 'ios', 'vendor' => 'fcm', 'push_token' => 'alice-token', 'device_id' => 'shared-handset',
        ]], $this->facade->getPushDevices($aliceId));

        // 同设备换号登录后，旧账号单端/全端退出均不能误删新账号当前绑定
        $bob = $this->registerVia('wechat', 'bob');
        $bobId = $bob['user']['id'];
        $bobSid = $this->sidOf($bob);
        $this->devices->upsert($bobId, $bobSid, 'ios', 'fcm', 'bob-token', 'shared-handset');

        $this->tokens->revoke($aliceId, $aliceSid);
        $this->tokens->revokeAll($aliceId);

        $this->assertSame([], $this->facade->getPushDevices($aliceId));
        $this->assertSame([[
            'platform' => 'ios', 'vendor' => 'fcm', 'push_token' => 'bob-token', 'device_id' => 'shared-handset',
        ]], $this->facade->getPushDevices($bobId));
    }

    public function testExpiredSessionCleanupCascadesPushDeviceRemovalWithoutDeletingReassignedDevice(): void
    {
        $alice1 = $this->registerVia();
        $aliceId = $alice1['user']['id'];
        $aliceSid1 = $this->sidOf($alice1);
        $alice2 = $this->loginVia();
        $aliceSid2 = $this->sidOf($alice2);

        $this->devices->upsert($aliceId, $aliceSid1, 'ios', 'fcm', 'alice-stale-token', 'alice-only-phone');
        $this->devices->upsert($aliceId, $aliceSid2, 'android', 'fcm', 'alice-shared-token', 'shared-phone');

        // 同设备切换给 Bob 后，shared-phone 的 session_id 更新为 Bob 的会话；
        // alice-only-phone 仍绑定 aliceSid1（未调用 logout 的自然过期场景）
        $bob = $this->registerVia('wechat', 'bob');
        $bobId = $bob['user']['id'];
        $bobSid = $this->sidOf($bob);
        $this->devices->upsert($bobId, $bobSid, 'android', 'fcm', 'bob-token', 'shared-phone');

        // 模拟 Alice 两端自然过期并进入 pruneStaleSessions 删除窗口（expires_at < now - 1 天）
        DB::table('user_refresh_tokens')->whereIn('id', [$aliceSid1, $aliceSid2])->update([
            'expires_at' => CarbonImmutable::now('UTC')->subDays(2)->format('Y-m-d H:i:sP'),
        ]);
        $pruned = TokenService::pruneStaleSessions();

        $this->assertSame(2, $pruned);
        $this->assertSame(0, DB::table('user_push_devices')->where('user_id', $aliceId)->count(), '自然过期清理经 ON DELETE CASCADE 清除绑定的推送设备与 token');
        $this->assertSame([[
            'platform' => 'android', 'vendor' => 'fcm', 'push_token' => 'bob-token', 'device_id' => 'shared-phone',
        ]], $this->facade->getPushDevices($bobId), '同设备新账号绑定不受旧账号过期清理级联影响');
        $this->assertSame(1, self::rowCount('user_push_devices'));
    }

    /** @throws JsonException */
    public function testBanAndAccountDeletionRemovePushDevices(): void
    {
        $alice = $this->registerVia();
        $aliceId = $alice['user']['id'];
        $aliceSid = $this->sidOf($alice);
        $this->devices->upsert($aliceId, $aliceSid, 'android', 'xiaomi', 'mi-token', 'mi-phone');

        $this->facade->banUser($aliceId, 'violation');
        $this->assertSame([], $this->facade->getPushDevices($aliceId));
        $this->assertSame(0, self::rowCount('user_push_devices'));
        $this->assertBusinessError(
            fn () => $this->devices->upsert($aliceId, $aliceSid, 'android', 'xiaomi', 'mi-token-2', 'mi-phone'),
            ErrorCode::ACCOUNT_BANNED,
            403,
        );

        // 账号注销经用户行外键级联清理推送设备行（含存量 session_id=NULL 行）
        $bob = $this->registerVia('wechat', 'bob');
        $bobId = $bob['user']['id'];
        $bobSid = $this->sidOf($bob);
        $this->devices->upsert($bobId, $bobSid, 'ios', 'apns', 'bob-apns', 'iphone');
        DB::table('user_push_devices')->insert([
            'id' => UuidV7::generate(),
            'user_id' => $bobId,
            'session_id' => null,
            'platform' => 'android',
            'vendor' => 'huawei',
            'push_token' => 'bob-legacy-token',
            'device_id' => 'bob-legacy-handset',
            'updated_at' => '2026-12-01 00:00:00+00',
        ]);
        $reauth = $this->reauthTicket($bob, 'wechat', 'bob', TicketStore::ACTION_DELETE);
        $this->account->delete($bobId, $bobSid, $reauth);
        $this->expireDeletionPeriod();

        $this->assertSame([], $this->facade->getPushDevices($bobId));
        $this->assertSame(0, self::rowCount('user_push_devices'));
    }

    /** @throws JsonException */
    public function testConcurrentUpsertAndRevokePreserveSessionInvariant(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $sid1 = $this->sidOf($session);

        // 方向 1：revoke 持会话锁未提交时，并发 upsert 等锁；revoke 提交后 upsert 必须 401 失败且无残留行
        $upsertResult = $this->runBlockedWorker(
            fn () => $this->tokens->revoke($userId, $sid1),
            [
                'action' => 'upsert_device',
                'user_id' => $userId,
                'sid' => $sid1,
                'platform' => 'ios',
                'vendor' => 'apns',
                'push_token' => 'race-token-1',
                'device_id' => 'race-device',
            ],
            'user_refresh_tokens',
        );
        $this->assertSame(['ok' => false, 'code' => ErrorCode::TOKEN_REVOKED], $upsertResult);
        $this->assertSame([], $this->facade->getPushDevices($userId));
        $this->assertSame(0, self::rowCount('user_push_devices'));

        // 方向 2：upsert 持会话锁未提交时，并发 revoke 等锁；upsert 提交后 revoke 完成并清理刚写入的绑定
        $session2 = $this->loginVia();
        $sid2 = $this->sidOf($session2);
        $revokeResult = $this->runBlockedWorker(
            fn () => $this->devices->upsert($userId, $sid2, 'android', 'fcm', 'race-token-2', 'race-device'),
            [
                'action' => 'revoke_session',
                'user_id' => $userId,
                'sid' => $sid2,
            ],
            'user_refresh_tokens',
        );
        $this->assertTrue($revokeResult['ok']);
        $this->assertSame([], $this->facade->getPushDevices($userId));
        $this->assertSame(0, self::rowCount('user_push_devices'));
    }

    /**
     * 在主连接事务中持锁等待并发工作进程阻塞到指定表后提交，验证两事务串行化结果。
     *
     * @throws JsonException
     */
    private function runBlockedWorker(callable $holdInTx, array $job, string $blockedTable): array
    {
        $worker = __DIR__ . '/fixtures/concurrency-worker.php';
        $environment = getenv();
        $environment['IDENTITY_WORKER_START_AT'] = sprintf('%.6F', microtime(true) + 0.05);
        $environment['IDENTITY_WORKER_INPUT'] = json_encode($job, JSON_THROW_ON_ERROR);

        DB::beginTransaction();
        $process = false;
        $pipes = [];
        try {
            $holdInTx();
            $process = proc_open(
                escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($worker),
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 4),
                $environment,
            );
            $this->assertIsResource($process);

            $deadline = microtime(true) + 8;
            $blocked = false;
            do {
                DB::select('SELECT pg_stat_clear_snapshot()');
                /** @noinspection SqlNoDataSourceInspection 由隔离的 PostgreSQL 集成测试执行。 */
                $blocked = (bool) DB::scalar(
                    'SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE query LIKE ? AND pg_backend_pid() = ANY(pg_blocking_pids(pid)))',
                    ["%$blockedTable%"],
                );
                if ($blocked) {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $deadline);

            DB::commit();
            $this->assertTrue($blocked, "工作进程必须阻塞在 $blockedTable 行锁上");
        } finally {
            if (DB::connection()->transactionLevel() > 0) {
                DB::rollBack();
            }
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), "工作进程异常退出：$stderr");

        return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
    }
}
