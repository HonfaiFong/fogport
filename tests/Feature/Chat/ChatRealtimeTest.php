<?php

declare(strict_types=1);

namespace tests\Feature\Chat;

use app\Modules\Chat\Service\ChatRealtimeService;
use app\queue\redis\fast\ChatRealtimeConsumer;
use app\support\Realtime\RealtimePusher;
use app\support\UuidV7;
use Illuminate\Support\Facades\DB;
use JsonException;
use tests\Support\HttpKernel;
use tests\Support\IdentityTestApp;

/**
 * 实时提醒合约（真实 push 内核桩 + 真实队列）：投递提交后才入队（DB::afterCommit）、
 * 任务只携带内部标识（事件 / 会话 / 亮相者）、消费帧为 {type, ts, data:{}} 发往
 * 会话成员的私有频道（禁止会话 ID、序号、正文与身份进帧）、亮相只推对端、
 * 消费按会话成员行与现行 PG 拉黑关系裁决（不接受任务自带目标）、
 * WS 或 consumer_fast 关闭零积压。
 */
final class ChatRealtimeTest extends ChatTestCase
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

        $this->directory = sys_get_temp_dir() . '/fogport-chat-push-test-' . bin2hex(random_bytes(8));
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
            HttpKernel::configurePush();
        }
        parent::tearDown();
    }

    public function testSendEnqueuesJobAfterCommitAndConsumerPushesContractFrameToBoth(): void
    {
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];

        // 发送成功（事务已提交）后任务才投递队列：载荷只含内部标识，无正文、无目标列表
        $view = $this->sendViaHttp($fixture['initiator'], $conversationId, ['body' => ['text' => '提醒正文绝不进帧']]);
        $jobs = $this->queuedRealtimeJobs();
        $this->assertCount(1, $jobs, json_encode($jobs));
        $this->assertSame(ChatRealtimeService::QUEUE, $jobs[0]['queue']);
        $this->assertSame(
            ['event' => ChatRealtimeService::EVENT_CHAT_SYNC_REQUIRED, 'conversation_id' => $conversationId],
            $jobs[0]['data'],
        );
        $this->assertStringNotContainsString('提醒正文绝不进帧', json_encode($jobs[0]));

        // 消费者（consumer_fast 同款薄壳 → 服务）向双方私有频道发起回环推送：data={}
        // （推送目标按成员 user_id 排序裁决，帧顺序与角色无关，按集合断言）
        $this->consumeQueue();
        [$first, $second] = $this->events();
        // 推送目标按成员 user_id 排序裁决，帧顺序与角色无关：按集合断言双方各一帧
        $pushed = array_map(
            static fn (array $frame): string => strtolower(substr((string) $frame['channels'][0], strlen('private-user-'))),
            [$first, $second],
        );
        sort($pushed);
        $expected = [strtolower($fixture['author']['id']), strtolower($fixture['initiator']['id'])];
        sort($expected);
        $this->assertSame($expected, $pushed);
        $this->assertFrame($first, $pushed[0], ChatRealtimeService::EVENT_CHAT_SYNC_REQUIRED);
        $this->assertFrame($second, $pushed[1], ChatRealtimeService::EVENT_CHAT_SYNC_REQUIRED);
        $this->assertSame('1', $view['seq']);
    }

    public function testFirstRevealNotifiesPeerAndSelfDevicesThenStaysSilentOnRepeat(): void
    {
        // 作者为未亮相 PERSONA：亮相动作生效并投递任务（REAL 成员创建即已亮相，是无操作）
        $fixture = $this->makePersonaConversation();
        $conversationId = $fixture['conversation']['id'];
        $authorId = strtolower($fixture['author']['id']);
        // 双方先各自归档：首次亮相解除双方归档，本人其他设备经自端帧感知
        $this->patchPreferences($fixture['author'], $conversationId, ['archived' => true]);
        $this->patchPreferences($fixture['initiator'], $conversationId, ['archived' => true]);
        $this->flushRealtimeQueue();

        $this->postEmptyObject($fixture['author'], "/v1/conversations/$conversationId/reveal");

        // 恰好两条任务：对端 PEER_REVEALED（携带亮相者），本人 SELF_SYNC_REQUIRED（只带目标本人）
        $jobs = $this->queuedRealtimeJobs();
        $this->assertCount(2, $jobs, json_encode($jobs));
        $peerJob = $jobs[0]['data']['event'] === ChatRealtimeService::EVENT_PEER_REVEALED ? $jobs[0] : $jobs[1];
        $selfJob = $jobs[0] === $peerJob ? $jobs[1] : $jobs[0];
        $this->assertSame(ChatRealtimeService::EVENT_PEER_REVEALED, $peerJob['data']['event']);
        $this->assertSame($conversationId, $peerJob['data']['conversation_id']);
        $this->assertSame($authorId, $peerJob['data']['actor_user_id'], '亮相任务携带亮相者标识');
        $this->assertArrayNotHasKey('targets', $peerJob['data'], '目标由消费者按成员行裁决，不入任务');
        $this->assertSame(ChatRealtimeService::EVENT_SELF_SYNC_REQUIRED, $selfJob['data']['event']);
        $this->assertSame($conversationId, $selfJob['data']['conversation_id']);
        $this->assertSame($authorId, $selfJob['data']['target_user_id'], '自端任务目标必须是亮相者本人（多端刷新）');
        $this->assertArrayNotHasKey('actor_user_id', $selfJob['data']);

        // 消费后对端收 PEER_REVEALED、本人收 SELF_SYNC_REQUIRED，帧载荷均为空对象
        $this->consumeQueue();
        [$first, $second] = $this->events();
        $initiatorId = strtolower($fixture['initiator']['id']);
        $peerFrame = $first['channels'][0] === "private-user-$initiatorId" ? $first : $second;
        $selfFrame = $first === $peerFrame ? $second : $first;
        $this->assertFrame($peerFrame, $initiatorId, ChatRealtimeService::EVENT_PEER_REVEALED);
        $this->assertFrame($selfFrame, $authorId, ChatRealtimeService::EVENT_SELF_SYNC_REQUIRED);

        // 首次亮相解除双方归档（归档恢复由 05-chat 自动恢复契约另行覆盖）
        foreach (DB::table('conversation_members')->where('conversation_id', $conversationId)->pluck('archived_at') as $archivedAt) {
            $this->assertNull($archivedAt, '首次亮相应解除双方归档');
        }

        // 重复亮相零写入：无任何新事件
        $this->postEmptyObject($fixture['author'], "/v1/conversations/$conversationId/reveal");
        $this->assertSame([], $this->queuedRealtimeJobs(), '重复亮相不得再投递任何任务');
        $this->consumeQueue();
        $this->assertCount(2, $this->events(), '重复亮相不得产生新帧');
    }

    public function testReadAdvancePushesSelfSyncFrameToOwnerOnly(): void
    {
        // 已读水位实际推进：SELF_SYNC 帧只推本人私有频道（绝不通知对端泄露已读行为）
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];
        $this->sendViaHttp($fixture['author'], $conversationId);
        $this->flushRealtimeQueue();

        $this->postRaw($fixture['initiator'], "/v1/conversations/$conversationId/read", ['last_read_seq' => '1'], 200);

        $consumer = new ChatRealtimeConsumer();
        foreach ($this->queuedRealtimeJobs() as $job) {
            $consumer->consume($job['data']);
        }
        $this->flushRealtimeQueue();

        $frames = $this->events();
        $this->assertCount(1, $frames, json_encode($frames));
        $this->assertFrame($frames[0], strtolower($fixture['initiator']['id']), ChatRealtimeService::EVENT_SELF_SYNC_REQUIRED);
    }

    public function testSelfSyncJobsDroppedOnBadShapeForeignTargetBlockAndInactiveOwner(): void
    {
        // SELF_SYNC 消费端安全守卫：形状 / 成员资格 / 拉黑 / 账号活跃逐层拦截
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];
        $service = $this->service();
        $initiatorId = strtolower($fixture['initiator']['id']);

        // 形状守卫：缺失 / 非法 UUID / 数组类型 target 一律静默丢弃
        $service->consume(['event' => ChatRealtimeService::EVENT_SELF_SYNC_REQUIRED, 'conversation_id' => $conversationId]);
        $service->consume(['event' => ChatRealtimeService::EVENT_SELF_SYNC_REQUIRED, 'conversation_id' => $conversationId, 'target_user_id' => 'not-a-uuid']);
        $service->consume(['event' => ChatRealtimeService::EVENT_SELF_SYNC_REQUIRED, 'conversation_id' => $conversationId, 'target_user_id' => ['00000000-0000-7000-8000-000000000000']]);
        $this->assertSame([], $this->events(), '非法形状自端任务必须被丢弃');

        // 伪造非成员 target：静默丢弃（目标必须经成员行现场复核）
        $service->consume(['event' => ChatRealtimeService::EVENT_SELF_SYNC_REQUIRED, 'conversation_id' => $conversationId, 'target_user_id' => UuidV7::generate()]);
        $this->assertSame([], $this->events(), '非成员目标的自端任务必须被丢弃');

        // 双向拉黑期间：静默丢弃
        $block = $this->blocks->blockUsersInternal($fixture['author']['id'], $fixture['initiator']['id'], 'CAN', '一条罐头');
        $service->consume(['event' => ChatRealtimeService::EVENT_SELF_SYNC_REQUIRED, 'conversation_id' => $conversationId, 'target_user_id' => $initiatorId]);
        $this->assertSame([], $this->events(), '拉黑期间自端任务必须被丢弃');
        $this->blocks->unblock($fixture['author']['id'], $block['id']);

        // 目标本人封禁：跳过零推送；注销：同样跳过
        DB::table('users')->where('id', $fixture['initiator']['id'])->update(['status' => 3]);
        $service->consume(['event' => ChatRealtimeService::EVENT_SELF_SYNC_REQUIRED, 'conversation_id' => $conversationId, 'target_user_id' => $initiatorId]);
        $this->assertSame([], $this->events(), '封禁目标停止提醒');
        $this->deleteUserRow($fixture['initiator']['id']);
        $service->consume(['event' => ChatRealtimeService::EVENT_SELF_SYNC_REQUIRED, 'conversation_id' => $conversationId, 'target_user_id' => $initiatorId]);
        $this->assertSame([], $this->events(), '注销目标停止提醒');

        // 对照：活跃成员目标恢复推送
        $service->consume(['event' => ChatRealtimeService::EVENT_SELF_SYNC_REQUIRED, 'conversation_id' => $conversationId, 'target_user_id' => $fixture['author']['id']]);
        [$frame] = $this->events();
        $this->assertFrame($frame, strtolower($fixture['author']['id']), ChatRealtimeService::EVENT_SELF_SYNC_REQUIRED);
    }

    public function testConsumerDerivesTargetsFromMembersAndRejectsArbitraryActor(): void
    {
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];
        $service = $this->service();

        // 任务自带的 targets / 非成员亮相者一律无效：目标只来自会话成员行
        $service->consume([
            'event' => ChatRealtimeService::EVENT_PEER_REVEALED,
            'conversation_id' => $conversationId,
            'actor_user_id' => '00000000-0000-7ccc-8000-000000000000',
            'targets' => [strtolower($fixture['author']['id'])],
        ]);
        $this->assertSame([], $this->events(), '非成员亮相者的任务必须被丢弃');

        // 成员亮相者：推对端
        $service->consume([
            'event' => ChatRealtimeService::EVENT_PEER_REVEALED,
            'conversation_id' => $conversationId,
            'actor_user_id' => $fixture['initiator']['id'],
        ]);
        [$frame] = $this->events();
        $this->assertFrame($frame, strtolower($fixture['author']['id']), ChatRealtimeService::EVENT_PEER_REVEALED);

        // 拉黑（PG 真值裁决）：消费跳过，不依赖可能滞后的会话 status
        $block = $this->blocks->blockUsersInternal($fixture['author']['id'], $fixture['initiator']['id'], 'CAN', '一条罐头');
        $service->consume([
            'event' => ChatRealtimeService::EVENT_CHAT_SYNC_REQUIRED,
            'conversation_id' => $conversationId,
        ]);
        $this->assertCount(1, $this->events(), '拉黑后不再推送');

        // 解除拉黑后恢复推送；目标资格复核跳过注销用户
        $this->blocks->unblock($fixture['author']['id'], $block['id']);
        DB::table('users')->where('id', $fixture['author']['id'])->delete();
        $service->consume([
            'event' => ChatRealtimeService::EVENT_CHAT_SYNC_REQUIRED,
            'conversation_id' => $conversationId,
        ]);
        $frames = $this->events();
        $this->assertCount(2, $frames, '只给仍活跃的成员推帧');
        $this->assertFrame($frames[1], strtolower($fixture['initiator']['id']), ChatRealtimeService::EVENT_CHAT_SYNC_REQUIRED);
    }

    public function testConsumerDropsInvalidJobsSilently(): void
    {
        $fixture = $this->makeConversation();
        $service = $this->service();
        $conversationId = $fixture['conversation']['id'];

        $service->consume(['event' => 'HACK', 'conversation_id' => $conversationId]);
        $service->consume([]);
        $service->consume(['event' => ChatRealtimeService::EVENT_CHAT_SYNC_REQUIRED, 'conversation_id' => 'not-a-uuid']);
        $service->consume(['event' => ChatRealtimeService::EVENT_PEER_REVEALED, 'conversation_id' => $conversationId]);
        $service->consume(['event' => ChatRealtimeService::EVENT_PEER_REVEALED, 'conversation_id' => $conversationId, 'actor_user_id' => 'not-a-uuid']);
        $service->consume(['event' => ChatRealtimeService::EVENT_CHAT_SYNC_REQUIRED, 'conversation_id' => '00000000-0000-7ccc-8000-000000000000']);
        $this->assertSame([], $this->events(), '非法载荷与不存在会话一律静默丢弃');

        // 合法任务携带多余键（含伪造 targets）仍按成员行现场裁决：推会话双方，绝不信任务自带目标
        $service->consume([
            'event' => ChatRealtimeService::EVENT_CHAT_SYNC_REQUIRED,
            'conversation_id' => $conversationId,
            'targets' => ['00000000-0000-7ccc-8000-000000000000'],
        ]);
        $frames = $this->events();
        $this->assertCount(2, $frames);
        $pushed = array_map(static fn (array $frame): string => substr((string) $frame['channels'][0], strlen('private-user-')), $frames);
        sort($pushed);
        $expected = [strtolower($fixture['initiator']['id']), strtolower($fixture['author']['id'])];
        sort($expected);
        $this->assertSame($expected, $pushed, '伪造 targets 不能重定向推送');
    }

    public function testNoBacklogWhenFastQueueOrPushDisabled(): void
    {
        // consumer_fast 关闭（QUEUE_FAST_ENABLED 默认 false）：不投递，零积压
        HttpKernel::configurePush(['QUEUE_FAST_ENABLED' => 'false']);
        try {
            $fixture = $this->makeConversation();
            $this->sendViaHttp($fixture['initiator'], $fixture['conversation']['id']);
            $this->assertSame([], $this->queuedRealtimeJobs(), '快速队列关闭时不投递避免积压');
            $this->flushRealtimeQueue();

            // WS 关闭：同样不投递
            HttpKernel::configurePush(['QUEUE_FAST_ENABLED' => 'true', 'WS_ENABLED' => 'false']);
            $this->sendViaHttp($fixture['author'], $fixture['conversation']['id']);
            $this->assertSame([], $this->queuedRealtimeJobs());
            $this->flushRealtimeQueue();

            // 推送密钥缺失：同样不投递
            HttpKernel::configurePush(['WS_ENABLED' => 'true', 'PUSH_APP_KEY' => '']);
            $this->sendViaHttp($fixture['initiator'], $fixture['conversation']['id']);
            $this->assertSame([], $this->queuedRealtimeJobs());
            $this->flushRealtimeQueue();
        } finally {
            // 恢复 HttpKernel 模拟部署的默认：consumer_fast 开启
            HttpKernel::configurePush(['QUEUE_FAST_ENABLED' => 'true']);
        }
    }

    public function testConsumerClassBindsServiceQueue(): void
    {
        // 队列名一致性契约：投递端与消费端必须同一队列
        $consumer = new ChatRealtimeConsumer();
        $this->assertSame(ChatRealtimeService::QUEUE, $consumer->queue);
        $this->assertSame('default', $consumer->connection);
    }

    /** 消费 chat-realtime 等待队列中的全部任务（与 consumer_fast 行为一致） */
    private function consumeQueue(): void
    {
        $consumer = new ChatRealtimeConsumer();
        foreach ($this->queuedRealtimeJobs() as $job) {
            $consumer->consume($job['data']);
        }
        $this->flushRealtimeQueue();
    }

    private function service(): ChatRealtimeService
    {
        return new ChatRealtimeService(
            new RealtimePusher(),
            $this->safetyFacade(),
            IdentityTestApp::services()['facade'],
        );
    }

    /**
     * @return list<array>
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

    private function assertFrame(array $request, string $userId, string $type): void
    {
        self::assertSame(["private-user-$userId"], $request['channels']);
        self::assertSame($type, $request['name']);
        $frame = json_decode($request['data'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['type' => $type, 'ts' => $frame['ts'], 'data' => []], $frame, '实时帧 payload data={}：禁止会话 ID、序号、正文与身份');
    }
}
