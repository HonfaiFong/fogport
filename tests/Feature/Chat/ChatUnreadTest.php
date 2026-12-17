<?php

declare(strict_types=1);

namespace tests\Feature\Chat;

use app\Modules\Chat\Service\ChatRealtimeService;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * M10 未读汇总与已读自端刷新（真实 PG + Redis + HTTP 边界）：
 * - 三类未读数与逐会话 unread_count 求和严格一致；archived_unread 是 total 子集；
 * - 双向拉黑隐藏 / 解除恢复；对端注销的会话按既有约定保持可见并照常计数；
 * - 与 M6 互动通知未读完全独立；撤回（含 IMAGE 前向白名单）后未读同步减一；
 * - 已读单调推进不回退，实际推进才投递仅推本人其他设备的 SELF_SYNC_REQUIRED（不泄露给对端）；
 * - 1 个 vs 20 个会话的未读汇总 SQL 查询次数恒定（无逐会话 N+1）。
 */
final class ChatUnreadTest extends ChatTestCase
{
    public function testUnreadSummaryMatchesPerConversationSumWithArchivedSubset(): void
    {
        $first = $this->makeConversation();
        $viewer = $first['initiator'];
        // 第二个会话由同一 viewer 从另一位作者的罐头发起（makeConversation 每次创建全新用户对）
        $secondAuthor = $this->makeCanUser();
        $secondCan = $this->createCanViaHttp($secondAuthor);
        $this->flushChatRateLimits([$viewer['id']], 'create');
        $secondConversationId = $this->createConversationViaHttp($viewer, 'CAN', $secondCan['id'])['id'];

        $this->sendViaHttp($first['author'], $first['conversation']['id'], ['body' => ['text' => '会话一第一条']]);
        $this->sendViaHttp($first['author'], $first['conversation']['id'], ['body' => ['text' => '会话一第二条']]);
        $this->sendViaHttp($secondAuthor, $secondConversationId, ['body' => ['text' => '会话二第一条']]);

        $summary = $this->getJson($viewer, '/v1/conversations/unread-count');
        $this->assertSame(['total' => 3, 'unread_conversations' => 2, 'archived_unread' => 0], $summary);

        // 逐会话 unread_count 求和与 total 严格一致（同一套谓词语义）
        $list = $this->getJson($viewer, '/v1/conversations');
        $this->assertSame(3, array_sum(array_map(static fn (array $item): int => $item['unread_count'], $list['items'])));

        // 归档其中一个会话：未读照常计入，并落入 archived_unread 子集
        $this->patchPreferences($viewer, $secondConversationId, ['archived' => true]);
        $summary = $this->getJson($viewer, '/v1/conversations/unread-count');
        $this->assertSame(['total' => 3, 'unread_conversations' => 2, 'archived_unread' => 1], $summary);

        // 已读会话一：total 与 unread_conversations 同步收缩，归档子集不受影响
        $this->postRaw($viewer, "/v1/conversations/{$first['conversation']['id']}/read", ['last_read_seq' => '2'], 200);
        $summary = $this->getJson($viewer, '/v1/conversations/unread-count');
        $this->assertSame(['total' => 1, 'unread_conversations' => 1, 'archived_unread' => 1], $summary);
    }

    public function testBlockedPeerHidesUnreadUntilUnblock(): void
    {
        $fixture = $this->makeConversation();
        $viewer = $fixture['initiator'];
        $this->sendViaHttp($fixture['author'], $fixture['conversation']['id']);
        $this->sendViaHttp($fixture['author'], $fixture['conversation']['id']);

        $this->assertSame(1, $this->getJson($viewer, '/v1/conversations/unread-count')['unread_conversations']);

        // 任一方向拉黑：会话对双方隐藏，未读一并排除
        $block = $this->blocks->blockUsersInternal($fixture['author']['id'], $viewer['id'], 'CAN', '一条罐头');
        $this->assertSame(['total' => 0, 'unread_conversations' => 0, 'archived_unread' => 0], $this->getJson($viewer, '/v1/conversations/unread-count'));
        $this->assertSame([], $this->getJson($viewer, '/v1/conversations')['items']);

        // 解除拉黑：可见性与未读恢复
        $this->blocks->unblock($fixture['author']['id'], $block['id']);
        $this->assertSame(['total' => 2, 'unread_conversations' => 1, 'archived_unread' => 0], $this->getJson($viewer, '/v1/conversations/unread-count'));
    }

    public function testPeerDeletedConversationHistoryStillCounts(): void
    {
        $fixture = $this->makeConversation();
        $viewer = $fixture['initiator'];
        $this->sendViaHttp($fixture['author'], $fixture['conversation']['id'], ['body' => ['text' => '注销前消息']]);

        // 对端注销：会话按列表既有约定保持可见（占位渲染），未读照常计数
        $this->deleteUserRow($fixture['author']['id']);
        $this->assertSame(['total' => 1, 'unread_conversations' => 1, 'archived_unread' => 0], $this->getJson($viewer, '/v1/conversations/unread-count'));
        $list = $this->getJson($viewer, '/v1/conversations');
        $this->assertCount(1, $list['items']);
        $this->assertSame('已注销用户', $list['items'][0]['peer']['display_name']);
    }

    public function testChatUnreadIsIndependentFromM6NotificationUnread(): void
    {
        $fixture = $this->makeConversation();
        $author = $fixture['author'];
        $initiator = $fixture['initiator'];

        // M6：对端评论本人罐头 → 互动通知未读 +1（作者视角）
        $this->postJson($initiator, "/v1/cans/{$fixture['can']['id']}/comments", ['content' => '一条评论', 'identity_mode' => 'REAL'], 201);
        $this->assertSame(1, $this->getJson($author, '/v1/notifications/unread-count')['total']);
        // Chat：无私聊消息 → 三类未读全零，绝不合并 M6 计数
        $this->assertSame(['total' => 0, 'unread_conversations' => 0, 'archived_unread' => 0], $this->getJson($author, '/v1/conversations/unread-count'));

        // 反向：私聊消息只进 Chat 未读，M6 通知计数不受影响
        $this->sendViaHttp($author, $fixture['conversation']['id']);
        $this->assertSame(['total' => 1, 'unread_conversations' => 1, 'archived_unread' => 0], $this->getJson($initiator, '/v1/conversations/unread-count'));
        $this->assertSame(1, $this->getJson($author, '/v1/notifications/unread-count')['total']);
        $this->assertSame(0, $this->getJson($initiator, '/v1/notifications/unread-count')['total']);
    }

    public function testRecalledMessageDecrementsUnreadIncludingImageWhitelist(): void
    {
        $fixture = $this->makeConversation();
        $author = $fixture['author'];
        $viewer = $fixture['initiator'];
        $conversationId = $fixture['conversation']['id'];

        $this->sendViaHttp($author, $conversationId, ['body' => ['text' => '将被撤回的消息']]);
        $this->assertSame(1, $this->getJson($viewer, '/v1/conversations/unread-count')['total']);

        // 撤回（窗口内）：未读立即减一，SYSTEM_RECALL 控制消息本身不计
        $result = $this->messages->recall($author['id'], $conversationId, 1);
        $this->assertSame('1', $result['target_seq']);
        $this->assertSame(['total' => 0, 'unread_conversations' => 0, 'archived_unread' => 0], $this->getJson($viewer, '/v1/conversations/unread-count'));

        // IMAGE 前向兼容白名单（写入端待 M9）：直接落库的未读 IMAGE 计入；撤回标记后排除
        DB::table('messages')->insert([
            'id' => UuidV7::generate(),
            'conversation_id' => $conversationId,
            'seq' => 3,
            'sender_user_id' => $author['id'],
            'msg_type' => 'IMAGE',
            'body' => '{}',
            'client_msg_id' => 'image-probe-1',
            'created_at' => CarbonImmutable::now()->format('Y-m-d\TH:i:s.uP'),
        ]);
        $this->assertSame(1, $this->getJson($viewer, '/v1/conversations/unread-count')['total'], 'IMAGE 属未读统计白名单（M9 前向兼容）');
        DB::table('messages')->where('seq', 3)->where('conversation_id', $conversationId)
            ->update(['recalled_at' => CarbonImmutable::now()->format('Y-m-d\TH:i:s.uP'), 'recall_seq' => 4, 'body' => '{}']);
        $this->assertSame(0, $this->getJson($viewer, '/v1/conversations/unread-count')['total']);
    }

    public function testReadWatermarkNeverRegressesAndOnlyActualAdvanceNotifiesSelf(): void
    {
        $fixture = $this->makeConversation();
        $viewer = $fixture['initiator'];
        $conversationId = $fixture['conversation']['id'];
        $this->sendViaHttp($fixture['author'], $conversationId);
        $this->sendViaHttp($fixture['author'], $conversationId);
        // 只观察已读投递：先清掉发送阶段的 CHAT_SYNC 任务
        $this->flushRealtimeQueue();

        // 水位推进到 2：SELF_SYNC 任务只带内部定位标识且目标本人
        $state = $this->postRaw($viewer, "/v1/conversations/$conversationId/read", ['last_read_seq' => '2'], 200);
        $this->assertSame('2', $state['last_read_seq']);
        $jobs = $this->queuedRealtimeJobs();
        $this->assertCount(1, $jobs, json_encode($jobs));
        $this->assertSame(ChatRealtimeService::EVENT_SELF_SYNC_REQUIRED, $jobs[0]['data']['event']);
        $this->assertSame($conversationId, $jobs[0]['data']['conversation_id']);
        $this->assertSame(strtolower($viewer['id']), $jobs[0]['data']['target_user_id'], '自端任务必须携带目标本人');
        $this->assertArrayNotHasKey('actor_user_id', $jobs[0]['data']);
        $this->flushRealtimeQueue();

        // 水位回退请求：实际水位不回退（零写入、零提醒）
        $state = $this->postRaw($viewer, "/v1/conversations/$conversationId/read", ['last_read_seq' => '1'], 200);
        $this->assertSame('2', $state['last_read_seq']);
        $this->assertSame([], $this->queuedRealtimeJobs(), '水位未推进不投递提醒');

        // 相同水位重复上报：同样零写入零提醒
        $this->postRaw($viewer, "/v1/conversations/$conversationId/read", ['last_read_seq' => '2'], 200);
        $this->assertSame([], $this->queuedRealtimeJobs());
    }

    public function testUnreadSummaryQueryCountIsConstantRegardlessOfConversationCount(): void
    {
        $this->makeSea(1);
        $viewer = $this->makeCanUser();
        $author = $this->makeCanUser();
        $can = $this->createCanViaHttp($author);
        $single = $this->createConversationViaHttp($viewer, 'CAN', $can['id']);
        $this->sendViaHttp($author, $single['id']);
        $this->assertSame(1, $this->getJson($viewer, '/v1/conversations/unread-count')['total']);

        $queriesWithOne = $this->capturedQueryCount(fn (): array => $this->conversations->unreadSummary($viewer['id']));

        // 20 个会话：汇总查询次数必须恒定（一次阻塞集合读 + 一条聚合 SQL，无逐会话循环）
        for ($i = 1; $i <= 19; $i++) {
            $author = $this->makeCanUser();
            $can = $this->createCanViaHttp($author);
            $this->flushChatRateLimits([$viewer['id']], 'create');
            $conversation = $this->createConversationViaHttp($viewer, 'CAN', $can['id']);
            $this->sendViaHttp($author, $conversation['id']);
        }
        $queriesWithTwenty = $this->capturedQueryCount(fn (): array => $this->conversations->unreadSummary($viewer['id']));

        $this->assertSame($queriesWithOne, $queriesWithTwenty, "1 个会话 $queriesWithOne 次查询 vs 20 个会话 $queriesWithTwenty 次查询");
        $this->assertSame(2, $queriesWithTwenty, '汇总应恰好是阻塞集合读 + 一条聚合 SQL');
        $this->assertSame(20, $this->getJson($viewer, '/v1/conversations/unread-count')['unread_conversations']);
    }

    /** 统计一次服务调用产生的 SQL 次数 */
    private function capturedQueryCount(callable $serviceCall): int
    {
        $connection = DB::connection();
        $connection->enableQueryLog();
        try {
            $serviceCall();

            return count($connection->getQueryLog());
        } finally {
            $connection->flushQueryLog();
            $connection->disableQueryLog();
        }
    }
}
