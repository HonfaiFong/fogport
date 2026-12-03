<?php

declare(strict_types=1);

namespace tests\Feature\Chat;

use app\exception\ErrorCode;
use app\Modules\Chat\Service\ChatRealtimeService;
use Illuminate\Support\Facades\DB;
use JsonException;
use tests\Support\IdentityTestApp;

/**
 * 真实 PG 独立连接的多进程并发（proc_open 并行拉起独立工作进程，同一时刻动手）：
 * 并发建聊恰好一次创建（其余复用）、并发发送序号无缺口无重复、同 client_msg_id
 * 恰好一条（幂等先查 + 用户对锁串行）、并发亮相恰好一条 SYSTEM_REVEAL、
 * 拉黑与会话写路径共用用户对锁不产生脏写。
 */
final class ChatConcurrencyTest extends ChatTestCase
{
    protected function tearDown(): void
    {
        // 工作进程里的 DB::afterCommit 会把提醒任务投进测试 Redis，用后即清
        IdentityTestApp::redis()->command('del', ['{redis-queue}-waiting' . ChatRealtimeService::QUEUE]);
        foreach ($this->markerFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function testConcurrentFromContentCreatesExactlyOnceAndOthersReuse(): void
    {
        $this->makeSea(1);
        $author = $this->makeCanUser();
        $persona = $this->personas->create($author['id'], '雾中分身', 'av-1', '迷茫');
        $can = $this->createCanViaHttp($author, ['identity_mode' => 'PERSONA', 'persona_id' => $persona['id']]);
        $initiator = $this->makeCanUser();
        $initiatorPersona = $this->personas->create($initiator['id'], '过客分身', 'av-3', '平静');

        $results = $this->runWorkers(array_map(static fn (int $i): array => [
            'action' => 'from-content',
            'user_id' => $initiator['id'],
            'source_id' => $can['id'],
            'mode' => 'PERSONA',
            'persona_id' => $initiatorPersona['id'],
        ], range(1, 4)));

        // 恰好一个 201（创建），其余 200（同身份复用同一会话）
        $conversationIds = [];
        $creations = 0;
        foreach ($results as $result) {
            $this->assertArrayNotHasKey('error', $result, '并发建聊必须是业务成功：' . json_encode($result));
            $conversationIds[] = $result['result']['created']['view']['id'];
            $creations += $result['result']['created']['created'] ? 1 : 0;
        }
        $this->assertSame(1, $creations, '恰好一次创建，其余复用');
        $this->assertCount(1, array_unique($conversationIds), '并发建聊收敛到同一会话');
        $this->assertSame(1, (int) DB::table('conversations')->count());
        $this->assertSame(2, (int) DB::table('conversation_members')->count());

        // 对端身份以 can_participants 为准：PERSONA 作者的成员行带分身标识
        $authorMember = DB::table('conversation_members')->where('user_id', $author['id'])->first();
        $this->assertSame($persona['id'], $authorMember->persona_id);
    }

    public function testConcurrentSendsAllocateGaplessUniqueSeqs(): void
    {
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];

        // 双方各 3 个进程同时发送（不同 client_msg_id）：序号严格 1..6 无缺口无重复
        $jobs = [];
        foreach ([[$fixture['initiator'], 'a'], [$fixture['author'], 'b']] as [$user, $prefix]) {
            foreach (range(1, 3) as $i) {
                $jobs[] = [
                    'action' => 'send',
                    'user_id' => $user['id'],
                    'conversation_id' => $conversationId,
                    'client_msg_id' => "$prefix-$i",
                    'text' => "并发消息 $prefix$i",
                ];
            }
        }
        $results = $this->runWorkers($jobs);

        foreach ($results as $result) {
            $this->assertArrayNotHasKey('error', $result, '并发发送必须是业务成功：' . json_encode($result));
            $this->assertTrue($result['result']['created'], '每个独立 client_msg_id 都是新消息');
        }
        $seqs = array_map(static fn (array $result): string => $result['result']['view']['seq'], $results);
        sort($seqs);
        $this->assertSame(['1', '2', '3', '4', '5', '6'], $seqs, '序号严格单调分配');
        $this->assertSame('6', (string) DB::table('conversations')->where('id', $conversationId)->value('last_seq'));
        $this->assertSame(6, (int) DB::table('messages')->count());
    }

    public function testConcurrentSameClientMsgIdCommitsExactlyOneMessage(): void
    {
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];

        // 4 个进程同一 client_msg_id 同正文同时发送：用户对锁串行 + 幂等先查 → 恰好一条
        $results = $this->runWorkers(array_map(static fn (int $i): array => [
            'action' => 'send',
            'user_id' => $fixture['initiator']['id'],
            'conversation_id' => $conversationId,
            'client_msg_id' => 'same-key',
            'text' => '同一条消息',
        ], range(1, 4)));

        $seqs = [];
        foreach ($results as $result) {
            $this->assertArrayNotHasKey('error', $result, '并发同键发送必须是业务成功（201 或 200）：' . json_encode($result));
            $seqs[] = $result['result']['view']['seq'];
        }
        $this->assertSame(['1'], array_unique($seqs), '重放与首发返回同一序号');
        $this->assertSame(1, (int) DB::table('messages')->count());
    }

    public function testConcurrentSameKeyDifferentBodyYieldsExactlyOneConflict(): void
    {
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];

        // 同 client_msg_id 不同正文：恰好一个 201，其余 409（幂等键冲突），不产生脏消息
        $jobs = [
            ['action' => 'send', 'user_id' => $fixture['initiator']['id'], 'conversation_id' => $conversationId, 'client_msg_id' => 'key-x', 'text' => '正文甲'],
            ['action' => 'send', 'user_id' => $fixture['initiator']['id'], 'conversation_id' => $conversationId, 'client_msg_id' => 'key-x', 'text' => '正文乙'],
            ['action' => 'send', 'user_id' => $fixture['initiator']['id'], 'conversation_id' => $conversationId, 'client_msg_id' => 'key-x', 'text' => '正文丙'],
        ];
        $results = $this->runWorkers($jobs);

        $outcomes = array_map(static fn (array $result): array => ['ok' => $result['ok'], 'code' => $result['code'] ?? null], $results);
        $successes = array_filter($outcomes, static fn (array $outcome): bool => $outcome['ok']);
        $conflicts = array_filter($outcomes, static fn (array $outcome): bool => !$outcome['ok'] && $outcome['code'] === ErrorCode::SEQ_CONFLICT);
        $this->assertCount(1, $successes, json_encode($outcomes));
        $this->assertCount(2, $conflicts);
        $this->assertSame(1, (int) DB::table('messages')->count());
    }

    public function testConcurrentRevealAndSendSerializeWithoutDuplicateSystemMessage(): void
    {
        // 作者为未亮相 PERSONA：亮相动作真正生效（REAL 成员创建即已亮相，是无操作）
        $fixture = $this->makePersonaConversation();
        $conversationId = $fixture['conversation']['id'];

        // 亮相与发送同时进行：用户对锁串行后，SYSTEM_REVEAL 恰好一条，seq 无缺口
        $results = $this->runWorkers([
            ['action' => 'reveal', 'user_id' => $fixture['author']['id'], 'conversation_id' => $conversationId],
            ['action' => 'reveal', 'user_id' => $fixture['author']['id'], 'conversation_id' => $conversationId],
            ['action' => 'send', 'user_id' => $fixture['initiator']['id'], 'conversation_id' => $conversationId, 'client_msg_id' => 'after-reveal', 'text' => '并发发言'],
        ]);

        foreach ($results as $result) {
            $this->assertArrayNotHasKey('error', $result, json_encode($result));
        }
        $this->assertSame(1, (int) DB::table('messages')->where('msg_type', 'SYSTEM_REVEAL')->count(), '并发亮相恰好一条系统消息');
        $this->assertSame(2, (int) DB::table('messages')->count());
        $seqs = DB::table('messages')->where('conversation_id', $conversationId)->orderBy('seq')->pluck('seq')->all();
        $this->assertSame(['1', '2'], array_map(static fn (int $seq): string => (string) $seq, $seqs));
    }

    public function testBothRevealProcessesReadingStaleStateStillCommitOneSystemMessage(): void
    {
        // 两个进程都在拿用户对锁前读到 identity_revealed=false（locateMembership 预读），
        // 成功门是锁内的条件 UPDATE 受影响行数：后到者零写入，绝不双 SYSTEM_REVEAL
        $fixture = $this->makePersonaConversation();
        $conversationId = $fixture['conversation']['id'];

        $results = $this->runWorkers([
            ['action' => 'reveal', 'user_id' => $fixture['author']['id'], 'conversation_id' => $conversationId],
            ['action' => 'reveal', 'user_id' => $fixture['author']['id'], 'conversation_id' => $conversationId],
            ['action' => 'reveal', 'user_id' => $fixture['author']['id'], 'conversation_id' => $conversationId],
        ]);
        foreach ($results as $result) {
            $this->assertArrayNotHasKey('error', $result, json_encode($result));
        }
        $reveals = DB::table('messages')->where('conversation_id', $conversationId)->where('msg_type', 'SYSTEM_REVEAL')->get();
        $this->assertCount(1, $reveals, '三个并发亮相只允许一条系统消息');
        $this->assertSame('1', (string) $reveals[0]->seq);
        $this->assertSame('1', (string) DB::table('conversations')->where('id', $conversationId)->value('last_seq'));
        $revealedRows = DB::table('conversation_members')
            ->where('conversation_id', $conversationId)
            ->where('user_id', $fixture['author']['id'])
            ->get();
        $this->assertSame(1, (int) $revealedRows[0]->identity_revealed);
        $this->assertCount(1, $revealedRows, '成员行不变式保持');
    }

    public function testConcurrentFromContentAndCommentOnSameCanDoNotDeadlock(): void
    {
        // 建聊锁序 users → cans 与评论写路径 users → cans 一致：同一发起者同一罐
        // 同时建聊与评论，两个动作都必须成功（任何锁序倒置都会以死锁 / 超时暴露）
        $this->makeSea(1);
        $author = $this->makeCanUser();
        $can = $this->createCanViaHttp($author);
        $initiator = $this->makeCanUser();

        $results = $this->runWorkers([
            ['action' => 'from-content', 'user_id' => $initiator['id'], 'source_id' => $can['id']],
            ['action' => 'comment', 'user_id' => $initiator['id'], 'can_id' => $can['id'], 'text' => '与建聊并发的评论'],
            ['action' => 'from-content', 'user_id' => $author['id'], 'source_id' => $can['id']],
            ['action' => 'comment', 'user_id' => $author['id'], 'can_id' => $can['id'], 'text' => '楼主并发评论'],
        ]);

        foreach ($results as $result) {
            $this->assertArrayNotHasKey('error', $result, '并发建聊 / 评论不允许未预期异常（含死锁）：' . json_encode($result));
        }
        // 楼主从自己的罐建聊是自聊 400；其余三个动作全部成功
        $outcomes = array_map(static fn (array $result): array => ['ok' => $result['ok'], 'code' => $result['code'] ?? null], $results);
        $this->assertCount(1, array_filter($outcomes, static fn (array $outcome): bool => !$outcome['ok'] && $outcome['code'] === 10001));
        $this->assertCount(3, array_filter($outcomes, static fn (array $outcome): bool => $outcome['ok']));
        $this->assertSame(1, (int) DB::table('conversations')->count());
        $this->assertSame(2, (int) DB::table('comments')->count());
    }

    /**
     * 拉黑与发送的两种确定提交顺序（锁屏障钉住先后，真实独立 PG 连接多进程）：
     * 先发送后拉黑——消息保留、会话转封闭；先拉黑后发送——发送 404 且零写入。
     */
    public function testSendThenBlockCommitOrderKeepsMessageAndClosesConversation(): void
    {
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];
        $marker = $this->markerFile();

        // 屏障：拉黑进程等待发送进程的完成标记（事务已提交、用户对锁已释放）后才动手
        $results = $this->runWorkers([
            ['action' => 'send', 'user_id' => $fixture['initiator']['id'], 'conversation_id' => $conversationId, 'client_msg_id' => 'order-1', 'text' => '先于拉黑的消息', 'marker_file' => $marker],
            ['action' => 'block', 'user_id' => $fixture['author']['id'], 'peer_id' => $fixture['initiator']['id'], 'wait_marker_file' => $marker],
        ]);

        foreach ($results as $result) {
            $this->assertArrayNotHasKey('error', $result, json_encode($result));
            $this->assertTrue($result['ok'], json_encode($result));
        }
        $this->assertSame(1, (int) DB::table('messages')->count(), '发送先提交：消息保留');
        $this->assertSame('CLOSED_BY_BLOCK', (string) DB::table('conversations')->where('id', $conversationId)->value('status'));
        $this->assertSame(1, (int) DB::table('user_blocks')->count());
    }

    public function testBlockThenSendCommitOrderRejectsSendWithNoWrites(): void
    {
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];
        $marker = $this->markerFile();

        // 屏障：发送进程等待拉黑进程的完成标记（拉黑事务已提交）后才动手
        $results = $this->runWorkers([
            ['action' => 'block', 'user_id' => $fixture['author']['id'], 'peer_id' => $fixture['initiator']['id'], 'marker_file' => $marker],
            ['action' => 'send', 'user_id' => $fixture['initiator']['id'], 'conversation_id' => $conversationId, 'client_msg_id' => 'order-2', 'text' => '晚于拉黑的消息', 'wait_marker_file' => $marker],
        ]);

        foreach ($results as $result) {
            $this->assertArrayNotHasKey('error', $result, json_encode($result));
        }
        $blocked = array_filter($results, static fn (array $result): bool => !$result['ok']);
        $this->assertCount(1, $blocked, json_encode($results));
        $this->assertSame(ErrorCode::CONVERSATION_NOT_FOUND, reset($blocked)['code'], '拉黑先提交：发送 404');
        $this->assertSame(0, (int) DB::table('messages')->count(), '发送零写入');
        $this->assertSame('CLOSED_BY_BLOCK', (string) DB::table('conversations')->where('id', $conversationId)->value('status'));
    }

    public function testUnblockRestoreWinsAgainstConcurrentEvents(): void
    {
        // 双向拉黑后再并发解除一边：解除事件按当前关系处理，会话保持封闭直到最后方向解除
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];
        $blockA = $this->blocks->blockUsersInternal($fixture['author']['id'], $fixture['initiator']['id'], 'CAN', '一条罐头');
        $blockB = $this->blocks->blockUsersInternal($fixture['initiator']['id'], $fixture['author']['id'], 'CAN', '一条罐头');

        $results = $this->runWorkers([
            ['action' => 'unblock', 'user_id' => $fixture['author']['id'], 'block_id' => $blockA['id']],
            ['action' => 'unblock', 'user_id' => $fixture['initiator']['id'], 'block_id' => $blockB['id']],
        ]);
        foreach ($results as $result) {
            $this->assertArrayNotHasKey('error', $result, json_encode($result));
        }
        $this->assertSame('ACTIVE', (string) DB::table('conversations')->where('id', $conversationId)->value('status'), '两个方向都解除后恢复');
        $this->assertSame(0, (int) DB::table('user_blocks')->count());
    }


    /** @var list<string> 跨进程屏障标记文件（tearDown 清理） */
    private array $markerFiles = [];

    private function markerFile(): string
    {
        // 屏障路径必须「尚不存在」：出现即代表对端事务已提交（tempnam 会立即建空文件，不可用）
        return $this->markerFiles[] = sys_get_temp_dir() . '/fogport-chat-barrier-' . bin2hex(random_bytes(8));
    }

    /**
     * 并行拉起 chat 工作进程（独立连接 PostgreSQL / Redis，同一时刻动手）。
     *
     * @param list<array> $jobs
     * @return list<array>
     * @throws JsonException
     */
    private function runWorkers(array $jobs): array
    {
        $worker = __DIR__ . '/fixtures/chat-worker.php';
        $environment = getenv();
        $environment['CHAT_WORKER_START_AT'] = sprintf('%.6F', microtime(true) + 1.5);

        $processes = [];
        foreach ($jobs as $index => $job) {
            $environment['CHAT_WORKER_INPUT'] = json_encode($job, JSON_THROW_ON_ERROR);
            $environment['CHAT_WORKER_INDEX'] = (string) $index;
            $processes[] = [proc_open(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($worker), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 4), $environment), $pipes];
        }

        $results = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "工作进程异常退出：$stderr");
            try {
                $results[] = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $decodeFailure) {
                self::fail("工作进程输出不是合法 JSON：{$decodeFailure->getMessage()}\nSTDOUT:\n$stdout\nSTDERR:\n$stderr");
            }
        }

        return $results;
    }
}
