<?php

declare(strict_types=1);

namespace tests\Feature\Chat;

use app\Modules\Safety\Service\BlockService;
use app\Modules\Safety\Service\ReportService;
use app\Modules\Safety\Service\TargetRegistry;
use Illuminate\Support\Facades\DB;
use support\Container;

/**
 * 拉黑与会话生命周期（真实 HTTP）：任一方向拉黑阻断会话并对双方隐藏、
 * 最后一个方向解除恢复原会话、拉黑后历史仍可举报（CONVERSATION 载体走生产
 * 注册表，只落库待人工复核）。授权一律直查 Safety PG 真值（无本地状态镜像），
 * 因此「拉黑即隐藏、解除即恢复」就是当前关系的直接反映；真实多进程共锁竞争
 * 与提交顺序交错见 ChatConcurrencyTest。
 */
final class ChatBlockTest extends ChatTestCase
{
    public function testAnyDirectionBlockHidesConversationForBothAndUnblockRestores(): void
    {
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];
        $this->sendViaHttp($fixture['author'], $conversationId, ['body' => ['text' => '拉黑前的消息']]);

        // 拉黑（作者拉黑发起方）：会话对双方隐藏，成员端点统一 404
        $block = $this->blocks->blockUsersInternal($fixture['author']['id'], $fixture['initiator']['id'], 'CAN', '一条罐头');
        foreach ([$fixture['author'], $fixture['initiator']] as $member) {
            $items = $this->getJson($member, '/v1/conversations')['items'];
            $this->assertSame([], array_values(array_filter($items, static fn (array $item): bool => $item['id'] === $conversationId)));
            $this->getJson($member, "/v1/conversations/$conversationId/messages", 404);
            $this->sendViaHttp($member, $conversationId, [], 404);
            $this->postRaw($member, "/v1/conversations/$conversationId/read", ['last_read_seq' => '0'], 404);
            $this->postEmptyObject($member, "/v1/conversations/$conversationId/reveal", 404);
        }

        // 解除拉黑：双方重新可见且历史完整
        $this->blocks->unblock($fixture['author']['id'], $block['id']);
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
        $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages", 404);

        // 只解除一边：会话仍被另一方向的拉黑阻断、保持隐藏
        $this->blocks->unblock($fixture['initiator']['id'], $blockByInitiator['id']);
        $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages", 404);
        $this->sendViaHttp($fixture['initiator'], $conversationId, [], 404);

        // 最后一个方向解除：恢复原会话
        $this->blocks->unblock($fixture['author']['id'], $blockByAuthor['id']);
        $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages");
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
        $service = new BlockService(new TargetRegistry([]));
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
        $this->assertSame(0, DB::table('user_blocks')->count());
    }
}
