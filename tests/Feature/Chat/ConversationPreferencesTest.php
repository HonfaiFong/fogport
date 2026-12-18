<?php

declare(strict_types=1);

namespace tests\Feature\Chat;

use app\Modules\Chat\Service\ChatRealtimeService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use tests\Support\HttpKernel;

/**
 * M10 会话置顶 / 归档、列表分区与自动恢复（真实 PG + Redis + HTTP 边界）：
 * - 置顶 / 取消置顶 / 归档 / 取消归档互斥与幂等（重复置顶不刷新顺序、归档清置顶、取消归档不恢复）；
 * - 严格 JSON 参数校验（空对象 / 双字段 / 非布尔 / 未知字段 400）；
 * - pinned / inbox / archive / 无 folder 旧列表兼容与游标域完全隔离；
 * - 双向拉黑与非成员统一 404；发送与首次亮相自动解除双方归档（重放 / 重复亮相 / 已读 / 撤回不解除）；
 * - 设置变化仅推本人其他设备不推对端；多进程并发置顶与发送 / 归档串行竞争。
 */
final class ConversationPreferencesTest extends ChatTestCase
{
    public function testCloseRequiresBothConsentsToReopen(): void
    {
        ['initiator' => $a, 'author' => $b, 'conversation' => $conversation] = $this->makeConversation();
        $base = '/v1/conversations/' . $conversation['id'];
        $this->assertTrue($this->postRaw($a, "$base/close", ['close_version' => 0], 200)['closed']);
        $this->sendViaHttp($b, $conversation['id'], [], 409);
        $this->assertTrue($this->postRaw($a, "$base/reopen", ['close_version' => 1], 200)['closed']);
        $this->assertTrue($this->postRaw($a, "$base/reopen", ['close_version' => 1], 200)['closed']);
        $this->assertFalse($this->postRaw($b, "$base/reopen", ['close_version' => 1], 200)['closed']);
        $this->sendViaHttp($b, $conversation['id']);
    }

    public function testPinAndUnpinAreIdempotentAndKeepOriginalOrder(): void
    {
        $first = $this->makeConversation();
        $viewer = $first['initiator'];
        $firstId = $first['conversation']['id'];
        // 第二个会话由同一 viewer 从另一位作者的罐头发起（makeConversation 每次创建全新用户对）
        $secondAuthor = $this->makeCanUser();
        $secondCan = $this->createCanViaHttp($secondAuthor);
        $this->flushChatRateLimits([$viewer['id']], 'create');
        $secondId = $this->createConversationViaHttp($viewer, 'CAN', $secondCan['id'])['id'];

        $state = $this->patchPreferences($viewer, $firstId, ['pinned' => true]);
        $this->assertTrue($state['pinned']);
        $this->assertNotNull($state['pinned_at']);
        $this->assertFalse($state['archived']);
        $this->assertNull($state['archived_at']);
        $memberRow = static fn (string $conversationId) => DB::table('conversation_members')
            ->where('conversation_id', $conversationId)->where('user_id', $viewer['id']);
        $firstPinnedAt = $memberRow($firstId)->value('pinned_at');

        // 重复置顶幂等：零写入，pinned_at 不刷新（排序键保持原值）
        $this->patchPreferences($viewer, $firstId, ['pinned' => true]);
        $this->assertSame($firstPinnedAt, $memberRow($firstId)->value('pinned_at'));

        // 后置顶的会话排前（pinned_at DESC, conversation_id DESC）
        $this->patchPreferences($viewer, $secondId, ['pinned' => true]);
        $pinned = $this->getJson($viewer, '/v1/conversations/pinned');
        $this->assertSame([$secondId, $firstId], array_column($pinned['items'], 'id'), json_encode($pinned['items']));
        foreach ($pinned['items'] as $item) {
            $this->assertTrue($item['me']['pinned']);
            $this->assertFalse($item['me']['archived']);
        }

        // 取消置顶：pinned_at 清空，置顶列表收缩
        $unpinned = $this->patchPreferences($viewer, $firstId, ['pinned' => false]);
        $this->assertFalse($unpinned['pinned']);
        $this->assertNull($unpinned['pinned_at']);
        $pinned = $this->getJson($viewer, '/v1/conversations/pinned');
        $this->assertSame([$secondId], array_column($pinned['items'], 'id'));

        // 旧列表仍能看到全部会话，me 布尔态同步；对端视图绝不含任何设置字段
        $legacy = $this->getJson($viewer, '/v1/conversations');
        $byId = array_column($legacy['items'], null, 'id');
        $this->assertFalse($byId[$firstId]['me']['pinned']);
        $this->assertTrue($byId[$secondId]['me']['pinned']);
        $this->assertSame(['mode', 'persona_id', 'revealed', 'last_read_seq', 'pinned', 'archived'], array_keys($byId[$firstId]['me']));
        $this->assertArrayNotHasKey('pinned', $byId[$firstId]['peer']);
        $this->assertArrayNotHasKey('archived', $byId[$firstId]['peer']);
    }

    public function testArchiveUnpinsAndUnarchiveDoesNotRestorePin(): void
    {
        $fixture = $this->makeConversation();
        $viewer = $fixture['initiator'];
        $conversationId = $fixture['conversation']['id'];
        $memberRow = static fn () => DB::table('conversation_members')
            ->where('conversation_id', $conversationId)->where('user_id', $viewer['id']);

        // 置顶后归档：归档自动取消置顶（互斥）
        $this->patchPreferences($viewer, $conversationId, ['pinned' => true]);
        $archived = $this->patchPreferences($viewer, $conversationId, ['archived' => true]);
        $this->assertTrue($archived['archived']);
        $this->assertNotNull($archived['archived_at']);
        $this->assertFalse($archived['pinned']);
        $this->assertNull($archived['pinned_at']);
        $this->assertNull($memberRow()->value('pinned_at'));
        $archivedAt = $memberRow()->value('archived_at');

        // 重复归档幂等：archived_at 不刷新
        $this->patchPreferences($viewer, $conversationId, ['archived' => true]);
        $this->assertSame($archivedAt, $memberRow()->value('archived_at'));

        // 取消归档：archived_at 清空，不恢复历史置顶
        $restored = $this->patchPreferences($viewer, $conversationId, ['archived' => false]);
        $this->assertFalse($restored['archived']);
        $this->assertNull($restored['archived_at']);
        $this->assertFalse($restored['pinned']);
        $this->assertNull($memberRow()->value('pinned_at'));

        // 反向：归档中的会话再置顶 → 置顶自动解除归档
        $this->patchPreferences($viewer, $conversationId, ['archived' => true]);
        $pinned = $this->patchPreferences($viewer, $conversationId, ['pinned' => true]);
        $this->assertTrue($pinned['pinned']);
        $this->assertFalse($pinned['archived']);
        $this->assertNull($memberRow()->value('archived_at'));

        // 数据库互斥 CHECK 兜底：同时置顶与归档直接被约束拒绝
        try {
            DB::table('conversation_members')
                ->where('conversation_id', $conversationId)->where('user_id', $viewer['id'])
                ->update(['archived_at' => '2026-12-17 08:00:00+00']);
            $this->fail('约束缺失，置顶与归档共存竟然写入成功');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // 归档只对本人生效：对端列表不受影响，也不收到设置变更提醒
        $peerView = $this->getJson($fixture['author'], '/v1/conversations');
        $this->assertCount(1, $peerView['items']);
        $this->assertFalse($peerView['items'][0]['me']['pinned']);
        $this->assertFalse($peerView['items'][0]['me']['archived']);
    }

    public function testStrictPreferenceValidation(): void
    {
        $fixture = $this->makeConversation();
        $viewer = $fixture['initiator'];
        $conversationId = $fixture['conversation']['id'];

        foreach ([
            '空对象' => [],
            '双字段' => ['pinned' => true, 'archived' => true],
            '双字段其一为 false' => ['pinned' => false, 'archived' => false],
            '字符串布尔' => ['pinned' => 'true'],
            '整数布尔' => ['pinned' => 1],
            '零值布尔' => ['archived' => 0],
            '显式 null' => ['pinned' => null],
            '未知字段' => ['muted' => true],
        ] as $label => $payload) {
            $response = $this->kernel()->request('PATCH', "/v1/conversations/$conversationId/preferences", [
                'token' => $viewer['token'],
                'remoteIp' => '198.18.99.7',
                'json' => $payload,
            ]);
            $this->assertSame(400, $response->status(), "「{$label}」必须 400：{$response->rawBody()}");
        }

        // 非对象请求体与表单请求同样 400（严格 JSON 边界）
        foreach ([['[true]', 'application/json'], ['null', 'application/json'], ['pinned=true', 'application/x-www-form-urlencoded']] as [$rawBody, $contentType]) {
            $response = $this->kernel()->request('PATCH', "/v1/conversations/$conversationId/preferences", [
                'token' => $viewer['token'],
                'remoteIp' => '198.18.99.7',
                'rawBody' => $rawBody,
                'contentType' => $contentType,
            ]);
            $this->assertSame(400, $response->status(), "非法请求体「{$rawBody}」必须 400：{$response->rawBody()}");
        }
    }

    public function testFolderPartitioningLegacyCompatAndCursorDomainIsolation(): void
    {
        $this->makeSea(1);
        $viewer = $this->makeCanUser();
        $conversationIds = [];
        for ($i = 0; $i < 4; $i++) {
            $author = $this->makeCanUser();
            $can = $this->createCanViaHttp($author);
            $this->flushChatRateLimits([$viewer['id']], 'create');
            $conversationIds[] = $this->createConversationViaHttp($viewer, 'CAN', $can['id'])['id'];
        }
        [$pinnedId, $archivedId, $firstInboxId, $secondInboxId] = $conversationIds;
        $this->patchPreferences($viewer, $pinnedId, ['pinned' => true]);
        $this->patchPreferences($viewer, $archivedId, ['archived' => true]);

        // 旧契约（无 folder）：全部可见会话 + me 布尔态增量字段
        $legacy = $this->getJson($viewer, '/v1/conversations');
        $this->assertCount(4, $legacy['items']);

        // 分区：inbox 非归档非置顶、archive 仅归档、pinned 仅置顶（列表按最近活动倒序，后建在前）
        $inbox = $this->getJson($viewer, '/v1/conversations?folder=inbox');
        $this->assertSame([$secondInboxId, $firstInboxId], array_column($inbox['items'], 'id'));
        $archive = $this->getJson($viewer, '/v1/conversations?folder=archive');
        $this->assertSame([$archivedId], array_column($archive['items'], 'id'));
        $pinned = $this->getJson($viewer, '/v1/conversations/pinned');
        $this->assertSame([$pinnedId], array_column($pinned['items'], 'id'));

        // inbox 分页：keyset 翻页无缺口，游标域绑定 inbox
        $firstPage = $this->getJson($viewer, '/v1/conversations?folder=inbox&limit=1');
        $this->assertSame([$secondInboxId], array_column($firstPage['items'], 'id'));
        $this->assertNotNull($firstPage['next_cursor']);
        $secondPage = $this->getJson($viewer, '/v1/conversations?folder=inbox&limit=1&cursor=' . $firstPage['next_cursor']);
        $this->assertSame([$firstInboxId], array_column($secondPage['items'], 'id'));
        $this->assertNull($secondPage['next_cursor']);

        // 跨域游标一律 400：inbox ↔ archive ↔ 旧列表 ↔ pinned 互传
        $digest = substr(hash('sha256', strtolower($viewer['id'])), 0, 16);
        $cursorFor = static fn (string $scope): string =>
            rtrim(strtr(base64_encode(json_encode(['t' => '2026-12-17T00:00:00.000000+00', 'id' => $firstInboxId, 's' => $scope])), '+/', '-_'), '=');
        foreach ([
            'inbox 游标传 archive' => "/v1/conversations?folder=archive&cursor={$firstPage['next_cursor']}",
            'inbox 游标传旧列表' => "/v1/conversations?cursor={$firstPage['next_cursor']}",
            'inbox 游标传 pinned' => "/v1/conversations/pinned?cursor={$firstPage['next_cursor']}",
            'pinned 域游标传 inbox' => '/v1/conversations?folder=inbox&cursor=' . $cursorFor("chat:pinned:$digest"),
            'archive 域游标传 pinned' => '/v1/conversations/pinned?cursor=' . $cursorFor("chat:archive:$digest"),
        ] as $label => $path) {
            $response = $this->kernel()->request('GET', $path, ['token' => $viewer['token']]);
            $this->assertSame(400, $response->status(), "「{$label}」必须 400：{$response->rawBody()}");
        }

        // 旧列表游标传 inbox：旧域 chat:{digest} 与 chat:inbox:{digest} 不互通
        $legacyPage = $this->getJson($viewer, '/v1/conversations?limit=1');
        $this->assertNotNull($legacyPage['next_cursor']);
        $response = $this->kernel()->request('GET', "/v1/conversations?folder=inbox&cursor={$legacyPage['next_cursor']}", ['token' => $viewer['token']]);
        $this->assertSame(400, $response->status(), '旧列表游标传 inbox 必须 400');

        // 跨账号游标拒绝：用户 A 各分区游标复用给用户 B（scope 摘要绑定登录者）一律 400，解码免查库直接拒绝
        $digestA = substr(hash('sha256', strtolower($viewer['id'])), 0, 16);
        $cursorInDomainOfA = static fn (string $scope): string =>
            rtrim(strtr(base64_encode(json_encode(['t' => '2026-12-17T00:00:00.000000+00', 'id' => $firstInboxId, 's' => $scope])), '+/', '-_'), '=');
        $userB = $this->makeCanUser();
        foreach ([
            'A 的 pinned 游标给 B' => '/v1/conversations/pinned?cursor=' . $cursorInDomainOfA("chat:pinned:$digestA"),
            'A 的 inbox 游标给 B' => '/v1/conversations?folder=inbox&cursor=' . $cursorInDomainOfA("chat:inbox:$digestA"),
            'A 的 archive 游标给 B' => '/v1/conversations?folder=archive&cursor=' . $cursorInDomainOfA("chat:archive:$digestA"),
        ] as $label => $path) {
            $response = $this->kernel()->request('GET', $path, ['token' => $userB['token']]);
            $this->assertSame(400, $response->status(), "「{$label}」必须 400：{$response->rawBody()}");
        }

        // 非法 folder 值与分区模式下的未知参数 / 越界 limit 一律 400（分区模式不做静默夹紧）；旧模式未知参数保持兼容
        $this->assertSame(400, $this->kernel()->request('GET', '/v1/conversations?folder=trash', ['token' => $viewer['token']])->status());
        $this->assertSame(400, $this->kernel()->request('GET', '/v1/conversations?folder=inbox&foo=1', ['token' => $viewer['token']])->status());
        $this->assertSame(400, $this->kernel()->request('GET', '/v1/conversations/pinned?foo=1', ['token' => $viewer['token']])->status());
        $this->assertSame(400, $this->kernel()->request('GET', '/v1/conversations/unread-count?limit=5', ['token' => $viewer['token']])->status());
        $this->assertSame(400, $this->kernel()->request('GET', '/v1/conversations/pinned?limit=0', ['token' => $viewer['token']])->status());
        $this->assertSame(400, $this->kernel()->request('GET', '/v1/conversations/pinned?limit=51', ['token' => $viewer['token']])->status());
        foreach ([
            '/v1/conversations?folder=inbox&limit=0',
            '/v1/conversations?folder=inbox&limit=51',
            '/v1/conversations?folder=archive&limit=0',
            '/v1/conversations?folder=archive&limit=51',
        ] as $path) {
            $response = $this->kernel()->request('GET', $path, ['token' => $viewer['token']]);
            $this->assertSame(400, $response->status(), "分区越界 limit 必须 400：{$path} → {$response->rawBody()}");
        }
        $legacyCompat = $this->kernel()->request('GET', '/v1/conversations?foo=1', ['token' => $viewer['token']]);
        $this->assertSame(200, $legacyCompat->status(), '旧模式未知参数保持既有兼容');
    }

    public function testBlockedAndNonMemberAndMissingConversationAre404(): void
    {
        $fixture = $this->makeConversation();
        $viewer = $fixture['initiator'];
        $conversationId = $fixture['conversation']['id'];

        // 任一方向拉黑：成员端点统一 404，列表分区全部隐藏
        $block = $this->blocks->blockUsersInternal($fixture['author']['id'], $viewer['id'], 'CAN', '一条罐头');
        $this->patchPreferences($viewer, $conversationId, ['pinned' => true], 404);
        $this->assertSame([], $this->getJson($viewer, '/v1/conversations?folder=inbox')['items']);
        $this->assertSame([], $this->getJson($viewer, '/v1/conversations?folder=archive')['items']);
        $this->assertSame([], $this->getJson($viewer, '/v1/conversations/pinned')['items']);
        $this->blocks->unblock($fixture['author']['id'], $block['id']);
        $this->patchPreferences($viewer, $conversationId, ['pinned' => true]);

        // 非成员与不存在的会话统一 404
        $stranger = $this->makeCanUser();
        $this->patchPreferences($stranger, $conversationId, ['pinned' => true], 404);
        $this->patchPreferences($viewer, '019b0000-0000-7000-8000-00000000miss', ['pinned' => true], 404);
        // 非法 UUID 形状在任何 PG 查询前 404（无 22P02 500）
        $this->patchPreferences($viewer, 'not-a-uuid', ['pinned' => true], 404);
    }

    public function testSendAndFirstRevealUnarchiveBothWhileIdempotentPathsDoNot(): void
    {
        $fixture = $this->makeConversation();
        $author = $fixture['author'];
        $initiator = $fixture['initiator'];
        $conversationId = $fixture['conversation']['id'];
        $archivedRows = static fn (): array => DB::table('conversation_members')
            ->where('conversation_id', $conversationId)->orderBy('user_id')
            ->pluck('archived_at', 'user_id')->all();

        // 双方各自归档 → 对端新发有效消息解除双方归档；未归档方的置顶不受影响
        $this->patchPreferences($author, $conversationId, ['archived' => true]);
        $this->patchPreferences($initiator, $conversationId, ['pinned' => true]);
        // sendViaHttp 断言 201（首发）；重放返回 200 由后续用例显式指定
        $sent = $this->sendViaHttp($author, $conversationId, ['body' => ['text' => '解除归档的消息']]);
        foreach ($archivedRows() as $archivedAt) {
            $this->assertNull($archivedAt, '双方归档都应被新消息解除');
        }
        $this->assertNotNull(DB::table('conversation_members')
            ->where('conversation_id', $conversationId)->where('user_id', $initiator['id'])->value('pinned_at'), '发送不影响置顶');

        // 幂等重放：首发解除归档后再归档，重放同一 client_msg_id 不解除归档
        $this->sendViaHttp($author, $conversationId, ['client_msg_id' => 'replay-key-unarchive', 'body' => ['text' => '重放不解除归档']]);
        $this->patchPreferences($initiator, $conversationId, ['archived' => true]);
        $this->sendViaHttp($author, $conversationId, ['client_msg_id' => 'replay-key-unarchive', 'body' => ['text' => '重放不解除归档']], 200);
        $rows = $archivedRows();
        $this->assertNotNull($rows[$initiator['id']], '重放不得解除归档');

        // 已读上报：不解除归档
        $this->postRaw($initiator, "/v1/conversations/$conversationId/read", ['last_read_seq' => $sent['seq']], 200);
        $rows = $archivedRows();
        $this->assertNotNull($rows[$initiator['id']]);

        // 撤回：不解除归档（新消息发送本身会先解除归档，撤回前重新归档）
        $this->sendViaHttp($author, $conversationId, ['client_msg_id' => 'recall-target-unarchive', 'body' => ['text' => '将被撤回']]);
        $this->patchPreferences($initiator, $conversationId, ['archived' => true]);
        $lastSeq = (int) DB::table('conversations')->where('id', $conversationId)->value('last_seq');
        $this->messages->recall($author['id'], $conversationId, $lastSeq);
        $rows = $archivedRows();
        $this->assertNotNull($rows[$initiator['id']], '撤回不得解除归档');

        // 首次亮真身解除双方归档；重复亮相不解除
        $personaFixture = $this->makePersonaConversation();
        $personaId = $personaFixture['conversation']['id'];
        $this->patchPreferences($personaFixture['author'], $personaId, ['archived' => true]);
        $this->patchPreferences($personaFixture['initiator'], $personaId, ['archived' => true]);
        $this->postEmptyObject($personaFixture['author'], "/v1/conversations/$personaId/reveal");
        foreach (DB::table('conversation_members')->where('conversation_id', $personaId)->pluck('archived_at') as $archivedAt) {
            $this->assertNull($archivedAt, '首次亮相应解除双方归档');
        }
        $this->patchPreferences($personaFixture['author'], $personaId, ['archived' => true]);
        $this->postEmptyObject($personaFixture['author'], "/v1/conversations/$personaId/reveal");
        $this->assertNotNull(DB::table('conversation_members')
            ->where('conversation_id', $personaId)->where('user_id', $personaFixture['author']['id'])->value('archived_at'), '重复亮相不得解除归档');
    }

    public function testPreferenceChangeNotifiesSelfDevicesOnly(): void
    {
        $fixture = $this->makeConversation();
        $viewer = $fixture['initiator'];
        $conversationId = $fixture['conversation']['id'];

        // 偏好实际变化：恰好一个自端任务，目标本人（绝不携带对端目标或设置内容）
        $this->patchPreferences($viewer, $conversationId, ['archived' => true]);
        $jobs = $this->queuedRealtimeJobs();
        $this->assertCount(1, $jobs, json_encode($jobs));
        $this->assertSame(ChatRealtimeService::EVENT_SELF_SYNC_REQUIRED, $jobs[0]['data']['event']);
        $this->assertSame(strtolower($viewer['id']), $jobs[0]['data']['target_user_id']);
        $this->assertArrayNotHasKey('actor_user_id', $jobs[0]['data']);
        $this->flushRealtimeQueue();

        // 幂等重复设置（状态未变）：零提醒
        $this->patchPreferences($viewer, $conversationId, ['archived' => true]);
        $this->assertSame([], $this->queuedRealtimeJobs());

        // WS 关闭：零积压（与快速队列同一投递开关链路）
        HttpKernel::configurePush(['WS_ENABLED' => 'false']);
        try {
            $this->patchPreferences($viewer, $conversationId, ['archived' => false]);
            $this->assertSame([], $this->queuedRealtimeJobs(), 'WS 关闭时不投递避免积压');
        } finally {
            HttpKernel::configurePush(['WS_ENABLED' => 'true']);
        }
    }

    /**
     * 置顶 / 归档分区多页游标翻页：同微秒 pinned_at 按 conversation_id DESC 稳定排序，
     * limit=1 逐页翻完无重复无遗漏，游标尽头收敛为 null。
     */
    public function testPinnedAndArchiveCursorPaginationWithStableOrdering(): void
    {
        $this->makeSea(1);
        $viewer = $this->makeCanUser();
        $conversationIds = [];
        for ($i = 0; $i < 6; $i++) {
            $author = $this->makeCanUser();
            $can = $this->createCanViaHttp($author);
            $this->flushChatRateLimits([$viewer['id']], 'create');
            $conversationIds[] = $this->createConversationViaHttp($viewer, 'CAN', $can['id'])['id'];
        }
        [$pinnedOldest, $pinnedSameA, $pinnedSameB] = $conversationIds;

        // 三个置顶：后两个并发同微秒（真实并发置顶可能同刻），首个更早
        $this->patchPreferences($viewer, $pinnedSameA, ['pinned' => true]);
        $this->patchPreferences($viewer, $pinnedSameB, ['pinned' => true]);
        $this->patchPreferences($viewer, $pinnedOldest, ['pinned' => true]);
        DB::table('conversation_members')->where('user_id', $viewer['id'])
            ->whereIn('conversation_id', [$pinnedSameA, $pinnedSameB])
            ->update(['pinned_at' => '2026-12-17 09:00:00.123456+00']);
        DB::table('conversation_members')->where('user_id', $viewer['id'])
            ->where('conversation_id', $pinnedOldest)
            ->update(['pinned_at' => '2026-12-17 08:00:00.000000+00']);

        // 归档三个
        $archivedIds = array_slice($conversationIds, 3);
        foreach ($archivedIds as $conversationId) {
            $this->patchPreferences($viewer, $conversationId, ['archived' => true]);
        }

        // 全序以服务整体返回为准（不依赖创建时序假设）
        $pinnedExpected = array_column($this->getJson($viewer, '/v1/conversations/pinned')['items'], 'id');
        // 同微秒的两条必须按 conversation_id DESC 稳定排序
        $this->assertSame(
            [max($pinnedSameA, $pinnedSameB), min($pinnedSameA, $pinnedSameB)],
            array_slice($pinnedExpected, 0, 2),
            json_encode($pinnedExpected),
        );
        $this->assertSame($pinnedOldest, $pinnedExpected[2]);
        // limit=1 逐页翻完：与全序一致、无重复无遗漏、尽头 null
        $this->assertSame($pinnedExpected, $this->paginateFully($viewer, '/v1/conversations/pinned'));

        $archiveExpected = array_column($this->getJson($viewer, '/v1/conversations?folder=archive')['items'], 'id');
        $this->assertCount(3, $archiveExpected, json_encode($archiveExpected));
        // 集合一致（顺序由 (last_msg_at DESC, id DESC) 决定，不依赖创建时序假设）
        $expectedSet = array_map('strtolower', $archivedIds);
        $actualSet = array_map('strtolower', $archiveExpected);
        sort($expectedSet);
        sort($actualSet);
        $this->assertSame($expectedSet, $actualSet, json_encode($archiveExpected));
        // limit=1 逐页翻完：与全序一致、无重复无遗漏
        $this->assertSame($archiveExpected, $this->paginateFully($viewer, '/v1/conversations?folder=archive'));
    }

    /** limit=1 逐页翻完一个列表，返回完整有序 ID 序列 */
    private function paginateFully(array $me, string $basePath): array
    {
        $separator = str_contains($basePath, '?') ? '&' : '?';
        $seen = [];
        $cursor = null;
        do {
            $path = $basePath . $separator . 'limit=1' . ($cursor !== null ? "&cursor=$cursor" : '');
            $page = $this->getJson($me, $path);
            foreach ($page['items'] as $item) {
                $seen[] = $item['id'];
            }
            $cursor = $page['next_cursor'];
        } while ($cursor !== null);

        return $seen;
    }

    public function testConcurrentPreferencesAndSendsSerializeExplainably(): void
    {
        $fixture = $this->makeConversation();
        $viewer = $fixture['initiator'];
        $author = $fixture['author'];
        $conversationId = $fixture['conversation']['id'];

        // 同一会话并发双置顶：用户对锁串行 → 恰好一次写入，两响应收敛同一 pinned_at
        $doublePin = $this->runWorkers([
            ['action' => 'preferences', 'user_id' => $viewer['id'], 'conversation_id' => $conversationId, 'field' => 'pinned', 'value' => true],
            ['action' => 'preferences', 'user_id' => $viewer['id'], 'conversation_id' => $conversationId, 'field' => 'pinned', 'value' => true],
        ]);
        $pinnedAts = [];
        foreach ($doublePin as $result) {
            $this->assertTrue($result['ok'], json_encode($result));
            $pinnedAts[] = $result['result']['pinned_at'];
        }
        $this->assertCount(1, array_unique($pinnedAts), '并发双置顶必须收敛到同一 pinned_at：' . json_encode($pinnedAts));

        // 同一用户并发操作两个不同会话（不同用户对锁，真实并行）：互不干扰
        $otherAuthor = $this->makeCanUser();
        $otherCan = $this->createCanViaHttp($otherAuthor);
        $this->flushChatRateLimits([$viewer['id']], 'create');
        $otherId = $this->createConversationViaHttp($viewer, 'CAN', $otherCan['id'])['id'];
        $parallelPins = $this->runWorkers([
            ['action' => 'preferences', 'user_id' => $viewer['id'], 'conversation_id' => $conversationId, 'field' => 'archived', 'value' => true],
            ['action' => 'preferences', 'user_id' => $viewer['id'], 'conversation_id' => $otherId, 'field' => 'pinned', 'value' => true],
        ]);
        foreach ($parallelPins as $result) {
            $this->assertTrue($result['ok'], json_encode($result));
        }
        $this->assertNotNull(DB::table('conversation_members')->where('conversation_id', $conversationId)->where('user_id', $viewer['id'])->value('archived_at'));
        $this->assertNotNull(DB::table('conversation_members')->where('conversation_id', $otherId)->where('user_id', $viewer['id'])->value('pinned_at'));

        // 先发送后归档（锁屏障钉住提交顺序）：消息保留，随后归档照常生效
        $this->patchPreferences($viewer, $conversationId, ['archived' => false]);
        $marker = $this->markerFile();
        $results = $this->runWorkers([
            ['action' => 'send', 'user_id' => $author['id'], 'conversation_id' => $conversationId, 'client_msg_id' => 'race-send-1', 'text' => '先于归档的消息', 'marker_file' => $marker],
            ['action' => 'preferences', 'user_id' => $viewer['id'], 'conversation_id' => $conversationId, 'field' => 'archived', 'value' => true, 'wait_marker_file' => $marker],
        ]);
        foreach ($results as $result) {
            $this->assertTrue($result['ok'], json_encode($result));
        }
        $this->assertNotNull(DB::table('conversation_members')->where('conversation_id', $conversationId)->where('user_id', $viewer['id'])->value('archived_at'), '发送先提交：归档随后生效');

        // 先归档后发送（锁屏障钉住提交顺序）：发送解除双方归档，结果可解释
        $this->patchPreferences($viewer, $conversationId, ['archived' => false]);
        $marker = $this->markerFile();
        $results = $this->runWorkers([
            ['action' => 'preferences', 'user_id' => $author['id'], 'conversation_id' => $conversationId, 'field' => 'archived', 'value' => true, 'marker_file' => $marker],
            ['action' => 'send', 'user_id' => $author['id'], 'conversation_id' => $conversationId, 'client_msg_id' => 'race-send-2', 'text' => '晚于归档的消息', 'wait_marker_file' => $marker],
        ]);
        foreach ($results as $result) {
            $this->assertTrue($result['ok'], json_encode($result));
        }
        $this->assertNull(DB::table('conversation_members')->where('conversation_id', $conversationId)->where('user_id', $author['id'])->value('archived_at'), '归档先提交：发送解除归档');
        $this->assertNull(DB::table('conversation_members')->where('conversation_id', $conversationId)->where('user_id', $viewer['id'])->value('archived_at'), '双方归档都随发送解除');
    }
}
