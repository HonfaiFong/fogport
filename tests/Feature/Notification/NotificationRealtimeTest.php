<?php

declare(strict_types=1);

namespace tests\Feature\Notification;

use app\Modules\Identity\Service\TicketStore;
use app\Modules\Notification\Service\NotificationRealtimeService;
use app\queue\redis\fast\NotificationRealtimeConsumer;
use app\support\Realtime\RealtimePusher;
use app\support\UuidV7;
use Illuminate\Support\Facades\DB;
use JsonException;
use tests\Support\HttpKernel;
use tests\Support\IdentityTestApp;
use tests\Support\InterceptLogs;

/**
 * Notification 实时刷新提醒契约（真实 push 内核桩 + 真实 Redis 队列）：
 * 提交后入队、仅携 notification_id、消费推 NOTIFICATION_SYNC_REQUIRED (data={})、
 * 已读/全部已读条件变更投递、伪造 targets/user_id 防护、重复帧与账号切换/重连一致、
 * 封禁/注销跳过、开关关闭零积压、推送/队列失败降级与日志脱敏。
 */
final class NotificationRealtimeTest extends NotificationTestCase
{
    private string $directory;

    /** @var resource|null */
    private $server = null;

    /** @var resource|null */
    private $serverLog = null;

    protected function setUp(): void
    {
        parent::setUp();
        HttpKernel::boot();

        $this->directory = sys_get_temp_dir() . '/fogport-noti-push-test-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory, 0700));
        $this->server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:0', dirname(__DIR__) . '/Realtime/fixtures/push-api.php'],
            [1 => ['file', "$this->directory/log", 'a'], 2 => ['pipe', 'w']],
            $pipes,
            env_vars: ['FOGPORT_TEST_PUSH_DIRECTORY' => $this->directory] + getenv(),
        );
        self::assertIsResource($this->server);
        $this->serverLog = $pipes[2];
        stream_set_timeout($this->serverLog, 5);
        $startup = fgets($this->serverLog) ?: '';
        self::assertSame(1, preg_match('~http://127\.0\.0\.1:[0-9]+~', $startup, $match), $startup);
        HttpKernel::configurePush(['PUSH_API_LISTEN' => $match[0]]);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            fclose($this->serverLog);
            proc_close($this->server);
            foreach (glob("$this->directory/*") as $file) {
                unlink($file);
            }
            rmdir($this->directory);
            HttpKernel::configurePush(['QUEUE_FAST_ENABLED' => 'true']);
        }
        parent::tearDown();
    }

    public function testInteractionEnqueuesJobAfterCommitAndConsumerPushesContractFrame(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('rt-alice');
        $bob = $this->makeCanUser('rt-bob');
        $carol = $this->makeCanUser('rt-carol');

        $can = $this->createCanViaHttp($alice, ['content' => '绝不进推送帧的罐头正文']);
        $bobComment = $this->commentViaHttp($bob, $can['id'], ['content' => '绝不进推送帧的评论正文']);
        $this->commentViaHttp($carol, $can['id'], ['content' => '绝不进推送帧的回复正文', 'reply_to_id' => $bobComment['id']]);
        $this->likeViaHttp($bob, $can['id']);

        $jobs = $this->queuedNotificationJobs();
        $this->assertCount(3, $jobs, '评论、回复、共鸣各投递 1 个刷新任务');
        foreach ($jobs as $job) {
            $this->assertSame(NotificationRealtimeService::QUEUE, $job['queue']);
            $this->assertSame(['notification_id'], array_keys($job['data']), '队列载荷仅含 notification_id');
            $raw = json_encode($job, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            foreach ([$alice['id'], $bob['id'], $carol['id'], '绝不进推送帧'] as $secret) {
                $this->assertStringNotContainsString($secret, $raw);
            }
        }

        $this->consumeQueue();
        $frames = $this->events();
        $this->assertCount(3, $frames);

        // 2 帧给 alice（评论 + 共鸣），1 帧给 bob（回复），全部为 data={} 空对象帧
        $channels = [];
        foreach ($frames as $frame) {
            $targetUser = strtolower(substr((string) $frame['channels'][0], strlen('private-user-')));
            $channels[] = $targetUser;
            $this->assertFrame($frame, $targetUser);
        }
        sort($channels);
        $expected = [strtolower($alice['id']), strtolower($alice['id']), strtolower($bob['id'])];
        sort($expected);
        $this->assertSame($expected, $channels);
    }

    public function testReadAndReadAllEnqueueOnlyWhenStateChangesAndKeepMultiDeviceConsistent(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('rt-read-alice');
        $bob = $this->makeCanUser('rt-read-bob');
        $carol = $this->makeCanUser('rt-read-carol');

        $can = $this->createCanViaHttp($alice);
        $this->commentViaHttp($bob, $can['id']);
        $this->commentViaHttp($carol, $can['id']);
        $this->likeViaHttp($bob, $can['id']);
        $this->flushNotificationQueue();

        $items = $this->listNotificationsViaHttp($alice)['items'];
        $this->assertCount(3, $items);

        // 批量已读 2 条未读 → 最多投递 1 个刷新任务
        $this->markReadViaHttp($alice, [$items[0]['id'], $items[1]['id']]);
        $jobs = $this->queuedNotificationJobs();
        $this->assertCount(1, $jobs, '批量已读仅投递 1 个任务');
        $this->consumeQueue();
        $frames = $this->events();
        $this->assertCount(1, $frames);
        $this->assertFrame($frames[0], strtolower($alice['id']));

        // 对已读项、他人项、未知项重复调用 read → 无状态变更，零任务
        $this->markReadViaHttp($alice, [$items[0]['id'], UuidV7::generate()]);
        $this->assertSame([], $this->queuedNotificationJobs(), '无实际状态变更不入队');

        // read-all 清除剩余 1 条未读 → 投递 1 个任务
        $this->markAllReadViaHttp($alice);
        $this->assertCount(1, $this->queuedNotificationJobs());
        $this->consumeQueue();
        $this->assertCount(2, $this->events());

        // 全部已读后再调用 read-all → 零任务
        $this->markAllReadViaHttp($alice);
        $this->assertSame([], $this->queuedNotificationJobs());

        // 第二设备 / 断线重连后 HTTP 计数始终严格等于本账号 PG 未读数
        $pgUnread = DB::table('notifications')->where('user_id', $alice['id'])->where('is_read', false)->count();
        $this->assertSame($pgUnread, $this->unreadCountViaHttp($alice)['total']);
    }

    public function testConsumerIgnoresForgedTargetsAndDropsInvalidPayloads(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('rt-sec-alice');
        $bob = $this->makeCanUser('rt-sec-bob');
        $attacker = $this->makeCanUser('rt-sec-attacker');

        $can = $this->createCanViaHttp($alice);
        $this->likeViaHttp($bob, $can['id']);
        $notificationId = $this->listNotificationsViaHttp($alice)['items'][0]['id'];
        $this->flushNotificationQueue();

        $service = $this->service();

        // 非法载荷与不存在 ID 静默丢弃
        $service->consume([]);
        $service->consume(['notification_id' => ['array-not-string']]);
        $service->consume(['notification_id' => 'not-a-uuid']);
        $service->consume(['notification_id' => UuidV7::generate()]);
        $this->assertSame([], $this->events(), '非法与不存在载荷静默丢弃');

        // 伪造 targets 与 user_id 必须被忽略：严格按 notifications.user_id 推给真正收件人 alice
        $service->consume([
            'notification_id' => $notificationId,
            'targets' => [strtolower($attacker['id'])],
            'user_id' => strtolower($attacker['id']),
        ]);
        $frames = $this->events();
        $this->assertCount(1, $frames);
        $this->assertFrame($frames[0], strtolower($alice['id']));
    }

    public function testConsumerSkipsBannedAndDeletedRecipients(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('rt-ban-alice');
        $bob = $this->makeCanUser('rt-del-bob');
        $carol = $this->makeCanUser('rt-act-carol');

        $canA = $this->createCanViaHttp($alice);
        $this->likeViaHttp($carol, $canA['id']);
        $aliceNotiId = $this->listNotificationsViaHttp($alice)['items'][0]['id'];

        $canB = $this->createCanViaHttp($bob);
        $this->likeViaHttp($carol, $canB['id']);
        $bobNotiId = $this->listNotificationsViaHttp($bob)['items'][0]['id'];
        $this->flushNotificationQueue();

        // 封禁 alice（banUser 本身会推 KICKED 踢下线，此处只核验无 NOTIFICATION_SYNC_REQUIRED）
        $this->facade->banUser($alice['id'], 'violation');
        $this->service()->consume(['notification_id' => $aliceNotiId]);
        $this->assertSame([], $this->syncEvents(), '封禁用户不得推送实时提醒');

        // 注销 bob（走真实 AccountDeletionService::delete）→ 消费跳过，不推送
        $bobSid = $this->sidOf($bob['session']);
        $bobReauth = $this->reauthTicket($bob['session'], 'wechat', 'rt-del-bob', TicketStore::ACTION_DELETE);
        $this->account->delete($bob['id'], $bobSid, $bobReauth);
        $this->expireDeletionPeriod();
        $this->service()->consume(['notification_id' => $bobNotiId]);
        $this->assertSame([], $this->syncEvents(), '注销用户不得推送实时提醒');
    }

    public function testDuplicateFramesAccountSwitchAndReconnectConsistency(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('rt-dup-alice');
        $bob = $this->makeCanUser('rt-dup-bob');

        $canA = $this->createCanViaHttp($alice);
        $this->likeViaHttp($bob, $canA['id']);
        $canB = $this->createCanViaHttp($bob);
        $this->likeViaHttp($alice, $canB['id']);

        $aliceNotiId = $this->listNotificationsViaHttp($alice)['items'][0]['id'];
        $bobNotiId = $this->listNotificationsViaHttp($bob)['items'][0]['id'];
        $this->flushNotificationQueue();

        // 重复消费同一任务（模拟重复帧）：仅产生幂等刷新信号，不改变 DB 与未读数
        $service = $this->service();
        $service->consume(['notification_id' => $aliceNotiId]);
        $service->consume(['notification_id' => $aliceNotiId]);
        $service->consume(['notification_id' => $bobNotiId]);

        $frames = $this->events();
        $this->assertCount(3, $frames);
        $this->assertFrame($frames[0], strtolower($alice['id']));
        $this->assertFrame($frames[1], strtolower($alice['id']));
        $this->assertFrame($frames[2], strtolower($bob['id']));

        // 切换账号 / 断线重连后各自重拉 HTTP，未读数与本账号 PG 记录严格一致
        $this->assertSame(
            DB::table('notifications')->where('user_id', $alice['id'])->where('is_read', false)->count(),
            $this->unreadCountViaHttp($alice)['total'],
        );
        $this->assertSame(
            DB::table('notifications')->where('user_id', $bob['id'])->where('is_read', false)->count(),
            $this->unreadCountViaHttp($bob)['total'],
        );
    }

    public function testNoBacklogWhenFastQueueOrPushDisabledAndHttpStillWorks(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('rt-off-alice');
        $bob = $this->makeCanUser('rt-off-bob');
        $can = $this->createCanViaHttp($alice);

        try {
            // consumer_fast 关闭：不入队零积压，但 HTTP 评论/列表/未读/已读完整可用
            HttpKernel::configurePush(['QUEUE_FAST_ENABLED' => 'false']);
            $this->commentViaHttp($bob, $can['id']);
            $this->assertSame([], $this->queuedNotificationJobs(), '快速队列关闭时不入队');
            $items = $this->listNotificationsViaHttp($alice)['items'];
            $this->assertCount(1, $items);
            $this->markReadViaHttp($alice, [$items[0]['id']]);
            $this->assertSame([], $this->queuedNotificationJobs());
            $this->assertSame(0, $this->unreadCountViaHttp($alice)['total']);

            // WS 关闭：不入队零积压，HTTP 共鸣落库照常工作
            HttpKernel::configurePush(['QUEUE_FAST_ENABLED' => 'true', 'WS_ENABLED' => 'false']);
            $this->likeViaHttp($bob, $can['id']);
            $this->assertSame([], $this->queuedNotificationJobs(), 'WS 关闭时不入队');
            $this->assertSame(1, $this->unreadCountViaHttp($alice)['likes']);

            // 推送凭据缺失：不入队零积压
            HttpKernel::configurePush(['WS_ENABLED' => 'true', 'PUSH_APP_KEY' => '']);
            $this->markAllReadViaHttp($alice);
            $this->assertSame([], $this->queuedNotificationJobs(), '推送密钥缺失时不入队');
            $this->assertSame(0, $this->unreadCountViaHttp($alice)['total']);
        } finally {
            HttpKernel::configurePush(['QUEUE_FAST_ENABLED' => 'true']);
        }
    }

    public function testQueueAndPushFailuresDegradeGracefullyWithSanitizedLogs(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('rt-fail-alice');
        $bob = $this->makeCanUser('rt-fail-bob');
        $can = $this->createCanViaHttp($alice);

        // 1) 队列写入失败（用 WRONGTYPE 制造真实 Redis 入队失败）：通知照常落库、互动不报错，仅记脱敏 warning
        $logs = InterceptLogs::default();
        $logs->clear();
        $queueKey = '{redis-queue}-waiting' . NotificationRealtimeService::QUEUE;
        IdentityTestApp::redis()->command('set', [$queueKey, 'wrongtype-to-trigger-queue-failure']);
        try {
            $comment = $this->commentViaHttp($bob, $can['id'], ['content' => '队列失败时也不能进日志的正文']);
        } finally {
            $this->flushNotificationQueue();
        }
        $items = $this->listNotificationsViaHttp($alice)['items'];
        $this->assertCount(1, $items, '队列失败不得回滚已落库通知');
        $notiId = $items[0]['id'];

        $dispatchWarnings = array_values(array_filter(
            $logs->getRecords(),
            static fn (array $r): bool => ($r['message'] ?? null) === 'notification-realtime 投递失败',
        ));
        $this->assertNotEmpty($dispatchWarnings, '队列失败必须记录 warning');
        $dispatchSerialized = json_encode($dispatchWarnings[0]['context'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        foreach ([$alice['id'], $bob['id'], $can['id'], $comment['id'], $notiId, '队列失败时也不能进日志的正文'] as $secret) {
            $this->assertStringNotContainsString($secret, $dispatchSerialized);
        }

        // 2) WS 推送端不可达：消费不抛异常，仅记脱敏 warning（仅 exception 类名，无用户 ID / 密钥 / 通知 ID）
        $logs->clear();
        HttpKernel::configurePush(['PUSH_API_LISTEN' => 'http://127.0.0.1:1']);
        try {
            $this->service()->consume(['notification_id' => $notiId]);
        } finally {
            HttpKernel::configurePush(['QUEUE_FAST_ENABLED' => 'true']);
        }

        $pushWarnings = array_values(array_filter(
            $logs->getRecords(),
            static fn (array $r): bool => ($r['message'] ?? null) === 'notification-realtime 推送失败',
        ));
        $this->assertCount(1, $pushWarnings, '推送异常必须记录 warning');
        $this->assertSame(['exception'], array_keys($pushWarnings[0]['context']));
        $pushSerialized = json_encode($pushWarnings[0]['context'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        foreach ([$alice['id'], $bob['id'], $notiId, HttpKernel::PUSH_APP_SECRET] as $secret) {
            $this->assertStringNotContainsString($secret, $pushSerialized);
        }
    }

    public function testConsumerClassBindsServiceQueue(): void
    {
        $consumer = new NotificationRealtimeConsumer();
        $this->assertSame(NotificationRealtimeService::QUEUE, $consumer->queue);
        $this->assertSame('default', $consumer->connection);
    }

    private function consumeQueue(): void
    {
        $consumer = new NotificationRealtimeConsumer();
        foreach ($this->queuedNotificationJobs() as $job) {
            $consumer->consume($job['data']);
        }
        $this->flushNotificationQueue();
    }

    private function service(): NotificationRealtimeService
    {
        return new NotificationRealtimeService(
            new RealtimePusher(),
            IdentityTestApp::services()['facade'],
        );
    }

    /**
     * @return list<array<string, mixed>>
     * @throws JsonException
     */
    private function events(): array
    {
        $file = "$this->directory/events";
        $lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];

        return array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            $lines === false ? [] : $lines,
        );
    }

    /** @return list<array<string, mixed>> 仅筛选 NOTIFICATION_SYNC_REQUIRED 帧 */
    private function syncEvents(): array
    {
        return array_values(array_filter(
            $this->events(),
            static fn (array $e): bool => ($e['name'] ?? null) === NotificationRealtimeService::EVENT_NOTIFICATION_SYNC_REQUIRED,
        ));
    }

    private function assertFrame(array $request, string $userId): void
    {
        self::assertSame(["private-user-$userId"], $request['channels']);
        self::assertSame(NotificationRealtimeService::EVENT_NOTIFICATION_SYNC_REQUIRED, $request['name']);
        $frame = json_decode($request['data'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            ['type' => NotificationRealtimeService::EVENT_NOTIFICATION_SYNC_REQUIRED, 'ts' => $frame['ts'], 'data' => []],
            $frame,
            '实时帧 data 必须为空对象，禁止正文、来源 ID 与身份泄露',
        );
    }
}
