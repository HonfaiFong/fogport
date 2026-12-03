<?php

declare(strict_types=1);

namespace tests\Feature\Chat;

use app\Modules\Chat\Listener\SyncConversationStatusOnBlockRelation;
use app\Modules\Safety\Service\BlockService;
use app\Modules\Safety\Service\ReportService;
use app\Modules\Safety\Service\TargetRegistry;
use Illuminate\Support\Facades\DB;
use PDO;
use support\Container;

/**
 * 拉黑与会话生命周期（真实 HTTP + 事件联动）：任一方向拉黑阻断会话并对双方隐藏、
 * 最后一个方向解除恢复原会话、拉黑后历史仍可举报（CONVERSATION 载体走生产注册表，
 * 只落库待人工复核）、blocked / unblocked 事件进入同一状态同步处理器——每次状态写
 * 都在用户对咨询锁的临界区内（独立连接在 UPDATE 边界拿不到锁），事件乱序 / 陈旧重放
 * 最终一致。HttpKernel 引导已注册生产 config/event.php 监听器，联动断言直接看落库状态；
 * 真实多进程共锁竞争见 ChatConcurrencyTest。
 */
final class ChatBlockTest extends ChatTestCase
{
    public function testAnyDirectionBlockHidesConversationForBothAndUnblockRestores(): void
    {
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];
        $this->sendViaHttp($fixture['author'], $conversationId, ['body' => ['text' => '拉黑前的消息']]);

        // 拉黑（作者拉黑发起方）：会话对双方隐藏，成员端点统一 404，状态置为 CLOSED_BY_BLOCK
        $block = $this->blocks->blockUsersInternal($fixture['author']['id'], $fixture['initiator']['id'], 'CAN', '一条罐头');
        $this->assertSame('CLOSED_BY_BLOCK', (string) DB::table('conversations')->where('id', $conversationId)->value('status'));
        foreach ([$fixture['author'], $fixture['initiator']] as $member) {
            $items = $this->getJson($member, '/v1/conversations')['items'];
            $this->assertSame([], array_values(array_filter($items, static fn (array $item): bool => $item['id'] === $conversationId)));
            $this->getJson($member, "/v1/conversations/$conversationId/messages", 404);
            $this->sendViaHttp($member, $conversationId, [], 404);
            $this->postRaw($member, "/v1/conversations/$conversationId/read", ['last_read_seq' => '0'], 404);
            $this->postEmptyObject($member, "/v1/conversations/$conversationId/reveal", 404);
        }

        // 解除拉黑：原会话恢复 ACTIVE，双方重新可见且历史完整
        $this->blocks->unblock($fixture['author']['id'], $block['id']);
        $this->assertSame('ACTIVE', (string) DB::table('conversations')->where('id', $conversationId)->value('status'));
        $messages = $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages");
        $this->assertSame('拉黑前的消息', $messages['items'][0]['body']['text']);
        $this->assertCount(1, $this->getJson($fixture['author'], '/v1/conversations')['items']);
    }

    public function testMutualBlocksNeedLastDirectionLiftedToRestore(): void
    {
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];

        // 双向各自拉黑
        $blockByInitiator = $this->blocks->blockUsersInternal($fixture['initiator']['id'], $fixture['author']['id'], 'CAN', '一条罐头');
        $blockByAuthor = $this->blocks->blockUsersInternal($fixture['author']['id'], $fixture['initiator']['id'], 'CAN', '一条罐头');
        $this->assertSame('CLOSED_BY_BLOCK', (string) DB::table('conversations')->where('id', $conversationId)->value('status'));

        // 只解除一边：会话仍被另一方向的拉黑阻断、保持隐藏
        $this->blocks->unblock($fixture['initiator']['id'], $blockByInitiator['id']);
        $this->assertSame('CLOSED_BY_BLOCK', (string) DB::table('conversations')->where('id', $conversationId)->value('status'));
        $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages", 404);

        // 最后一个方向解除：恢复原会话
        $this->blocks->unblock($fixture['author']['id'], $blockByAuthor['id']);
        $this->assertSame('ACTIVE', (string) DB::table('conversations')->where('id', $conversationId)->value('status'));
        $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages");
    }

    public function testStaleEventsReplayConvergeToCurrentRelationStatus(): void
    {
        // 正反陈旧事件重放取实际双方（无关用户对的会话不变已由锁审计用例覆盖）
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];
        [$blocker, $blocked] = [$fixture['author']['id'], $fixture['initiator']['id']];
        $block = $this->blocks->blockUsersInternal($blocker, $blocked, 'CAN', '一条罐头');
        $this->assertSame('CLOSED_BY_BLOCK', (string) DB::table('conversations')->where('id', $conversationId)->value('status'));

        // 重放陈旧的 unblocked 事件（解除并未发生）：据当前关系（仍拉黑）保持封闭、零写入
        (new SyncConversationStatusOnBlockRelation())->handle([
            'blocker_user_id' => $blocker,
            'blocked_user_id' => $blocked,
        ]);
        $this->assertSame('CLOSED_BY_BLOCK', (string) DB::table('conversations')->where('id', $conversationId)->value('status'));

        // 解除后重放陈旧的 blocked 事件：据当前关系（无拉黑）不重新封闭；活跃会话零写入
        $this->blocks->unblock($blocker, $block['id']);
        (new SyncConversationStatusOnBlockRelation())->handle([
            'blocker_user_id' => $blocker,
            'blocked_user_id' => $blocked,
        ]);
        (new SyncConversationStatusOnBlockRelation())->handle([
            'blocker_user_id' => $blocker,
            'blocked_user_id' => $blocked,
        ]);
        $this->assertSame('ACTIVE', (string) DB::table('conversations')->where('id', $conversationId)->value('status'));
    }

    /**
     * 事件交错回归（锁审计法，与 /tmp 复现同源）：处理器每次写 conversations.status 的
     * UPDATE 边界，用独立 PG 连接尝试拿同一把用户对咨询锁——两次都必须拿不到，
     * 证明「读真值 → 条件写」整体在用户对锁的临界区内。旧监听器无锁：到达状态 UPDATE 时
     * 锁必然可获，根因直接暴露（主线程 /tmp 复现用例已在旧代码上失败）。
     * 同时断言目标用户对状态正确收敛，而无关用户对的会话不受影响（库内双方成员约束）。
     */
    public function testEveryStatusWriteHoldsTheUserPairLock(): void
    {
        $fixture = $this->makeConversation();
        [$blocker, $blocked] = [$fixture['author']['id'], $fixture['initiator']['id']];
        $conversationId = $fixture['conversation']['id'];
        $other = $this->makeCanUser();
        $otherConversation = $this->createConversationViaHttp($other, 'CAN', $fixture['can']['id']);

        // 独立 PG 连接尝试拿同一把用户对锁（pg_try_advisory_xact_lock，同 hashtextextended 键）
        $dbConfig = DB::connection()->getConfig();
        $separate = new PDO(
            "pgsql:host={$dbConfig['host']};port={$dbConfig['port']};dbname={$dbConfig['database']}",
            $dbConfig['username'],
            $dbConfig['password'],
        );
        $tryLock = $separate->prepare('select pg_try_advisory_xact_lock(hashtextextended(?, 0))');
        $pair = [strtolower($blocker), strtolower($blocked)];
        sort($pair, SORT_STRING);
        $key = "user-pair:{$pair[0]}|{$pair[1]}";
        $lockAvailability = [];

        DB::connection()->beforeExecuting(function (string $sql) use ($key, $tryLock, &$lockAvailability): void {
            if (str_starts_with($sql, 'update "conversations" set "status"')) {
                $tryLock->execute([$key]);
                $lockAvailability[] = (bool) $tryLock->fetchColumn();
                $tryLock->closeCursor();
            }
        });

        try {
            $block = $this->blocks->blockUsersInternal($blocker, $blocked, 'CAN', '一条罐头');
            $this->assertSame('CLOSED_BY_BLOCK', (string) DB::table('conversations')->where('id', $conversationId)->value('status'));
            $this->assertSame('ACTIVE', (string) DB::table('conversations')->where('id', $otherConversation['id'])->value('status'), '无关用户对的会话不受影响');

            $this->blocks->unblock($blocker, $block['id']);
            $this->assertSame('ACTIVE', (string) DB::table('conversations')->where('id', $conversationId)->value('status'));
            $this->assertSame('ACTIVE', (string) DB::table('conversations')->where('id', $otherConversation['id'])->value('status'));
        } finally {
            // 释放带审计钩子的测试连接（armed 语义不需要，本用例持续采样两次状态写）
            DB::purge();
        }

        // 封闭与恢复两次状态写在 UPDATE 边界都必须持有用户对锁（独立连接拿不到）
        $this->assertSame([false, false], $lockAvailability, '两次状态写都必须在用户对咨询锁的临界区内');
    }

    public function testConversationReportResolvesPeerEvenAfterBlockAndStaysPending(): void
    {
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];
        $reporter = $fixture['initiator'];

        // 生产组合根：CONVERSATION 载体由 Chat 注册解析器（无自动处置器）
        $reports = Container::get(ReportService::class);
        $result = $reports->submit(strtolower($reporter['id']), 'CONVERSATION', strtoupper($conversationId), 'HARASSMENT');
        $this->assertSame(1, $result['status'], 'CONVERSATION 只落库待人工复核');
        $row = DB::table('reports')->where('target_type', 'CONVERSATION')->first();
        $this->assertSame($fixture['author']['id'], $row->target_user_id, '穿透解析出底层对端真实用户');

        // 拉黑后历史仍可举报（不做拉黑过滤）；重复举报 409；非成员 404
        $block = $this->blocks->blockUsersInternal($fixture['author']['id'], $reporter['id'], 'CAN', '一条罐头');
        $this->assertBusinessError(
            fn () => $reports->submit(strtolower($reporter['id']), 'CONVERSATION', strtolower($conversationId), 'YP'),
            30004, 409,
        );
        $stranger = $this->makeCanUser();
        $this->assertBusinessError(
            fn () => $reports->submit(strtolower($stranger['id']), 'CONVERSATION', strtolower($conversationId), 'YP'),
            10004, 404,
        );
        $this->blocks->unblock($fixture['author']['id'], $block['id']);
    }

    public function testBlockedPairCannotRecreateConversationUntilBothDirectionsClear(): void
    {
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];
        $canId = $fixture['can']['id'];

        // 拉黑期间：from-content 对隐藏会话统一 404（复用路径同样被授权复核拦截）
        $block = $this->blocks->blockUsersInternal($fixture['author']['id'], $fixture['initiator']['id'], 'CAN', '一条罐头');
        $this->postRaw($fixture['initiator'], '/v1/conversations/from-content', [
            'source_type' => 'CAN',
            'source_id' => $canId,
            'my_identity_mode' => 'REAL',
        ], 404);

        // 解除后复用：同身份 200 且是原会话
        $this->blocks->unblock($fixture['author']['id'], $block['id']);
        $this->assertSame(
            $conversationId,
            $this->createConversationViaHttp($fixture['initiator'], 'CAN', $canId, [], 200)['id'],
        );
    }

    public function testRegistryInProductionContainerResolvesConversationCarrier(): void
    {
        // 组合根契约：CONVERSATION 有解析器、无处置器（举报不自动处置）
        $registry = Container::get(TargetRegistry::class);
        $fixture = $this->makeConversation();
        $resolved = $registry->resolve('CONVERSATION', $fixture['conversation']['id'], $fixture['initiator']['id']);
        $this->assertSame($fixture['author']['id'], $resolved->targetUserId);
        $this->assertSame('CONVERSATION', $resolved->sourceType);
        $this->assertSame('一条会话', $resolved->displayLabel);
        $this->assertNull($registry->handler('CONVERSATION'), 'CONVERSATION 不注册自动处置器');
    }

    public function testBlockServiceKeepsLegacyBehaviorUnderPairLock(): void
    {
        // 用户对锁协议不改变旧语义：重复拉黑 409、自拉黑 400、注销清理双向
        [$alice, $bob] = [$this->makeCanUser()['id'], $this->makeCanUser()['id']];
        $service = new BlockService(new TargetRegistry());
        $service->blockUsersInternal($alice, $bob, 'CAN', '一条罐头');
        $this->assertBusinessError(
            fn () => $service->blockUsersInternal($alice, $bob, 'CAN', '一条罐头'),
            30002, 409,
        );
        $this->assertBusinessError(
            fn () => $service->blockUsersInternal($alice, $alice, 'CAN', '一条罐头'),
            30003, 400,
        );
        $this->assertTrue($service->isMutuallyBlocked($alice, $bob));
        $this->assertSame(1, $service->cleanupForDeletedUser($alice));
        $this->assertFalse($service->isMutuallyBlocked($alice, $bob));
        $this->assertSame(0, (int) DB::table('user_blocks')->count());
    }
}
