<?php

declare(strict_types=1);

namespace tests\Feature\Chat;

use app\exception\ErrorCode;
use Illuminate\Support\Facades\DB;

/**
 * 从内容发起私聊（真实 HTTP）：目标解析（罐头 / 评论）、身份规则与幂等复用、
 * 禁自聊、统一 404、会话列表（最近活动 keyset、域绑定游标、未读数、脱敏对端）、
 * 已建会话独立于来源后续删除。
 */
final class ChatApiTest extends ChatTestCase
{
    public function testCreateFromCanResolvesPersonaAuthorAndMasksPeerUntilReveal(): void
    {
        $this->makeSea(1);
        $author = $this->makeCanUser();
        $persona = $this->personas->create($author['id'], '夜航分身', 'av-2', '疲惫');
        $can = $this->createCanViaHttp($author, ['identity_mode' => 'PERSONA', 'persona_id' => $persona['id']]);
        $initiator = $this->makeCanUser();

        $view = $this->createConversationViaHttp($initiator, 'CAN', strtoupper($can['id']));

        // 对端未亮真身：分身白名单只含四字段，绝不携带底层 user_id / persona_id / 昵称
        $this->assertSame(
            ['mode', 'display_name', 'avatar_code', 'mood_tag'],
            array_keys($view['peer']),
        );
        $this->assertSame('PERSONA', $view['peer']['mode']);
        $this->assertSame('夜航分身', $view['peer']['display_name']);
        $this->assertArrayNotHasKey('user_id', $view['peer']);
        $this->assertArrayNotHasKey('persona_id', $view['peer']);
        $this->assertSame('CAN', $view['source_type']);
        $this->assertSame(0, $view['unread_count']);
        $this->assertNull($view['last_msg_preview']);
        $this->assertSame('0', $view['me']['last_read_seq']);
        $this->assertTrue($view['me']['revealed'], 'REAL 发起者从创建起对端可见');
        $this->assertSame('REAL', $view['me']['mode']);

        // 落库：pair_key 幂等键 + 双方成员初始身份与可见性
        $conversation = DB::table('conversations')->where('id', $view['id'])->first();
        $this->assertSame('CAN', $conversation->source_type);
        $this->assertSame(0, (int) $conversation->last_seq);
        $members = DB::table('conversation_members')->where('conversation_id', $view['id'])->orderBy('user_id')->get();
        $this->assertCount(2, $members);
        $initiatorRow = $members->firstWhere('user_id', $initiator['id']);
        $authorRow = $members->firstWhere('user_id', $author['id']);
        $this->assertSame('REAL', $initiatorRow->initial_mode);
        $this->assertSame(1, (int) $initiatorRow->identity_revealed, 'REAL 成员从创建起可见');
        $this->assertSame('PERSONA', $authorRow->initial_mode);
        $this->assertSame(0, (int) $authorRow->identity_revealed, 'PERSONA 成员初始脱敏');
        $this->assertSame($persona['id'], $authorRow->persona_id);
        $this->assertSame(0, (int) $authorRow->last_read_seq);

        // 作者视角渲染：对端是 REAL 发起者（真身可见），自己的成员身份仍是未亮相分身
        $authorView = $this->getJson($author, '/v1/conversations');
        $this->assertSame('REAL', $authorView['items'][0]['peer']['mode']);
        $this->assertSame($initiator['id'], $authorView['items'][0]['peer']['user_id']);
        $this->assertSame('PERSONA', $authorView['items'][0]['me']['mode']);
        $this->assertFalse($authorView['items'][0]['me']['revealed']);
        // 契约视图包含会话当前水位 last_seq（十进制字符串）
        $this->assertSame('0', $authorView['items'][0]['last_seq']);
        $this->assertSame('0', $view['last_seq']);
    }

    public function testRepeatedCreateReusesConversationAndIdentitySwitchConflicts(): void
    {
        $this->makeSea(1);
        $author = $this->makeCanUser();
        $persona = $this->personas->create($author['id'], '雾中分身', 'av-1', '迷茫');
        $can = $this->createCanViaHttp($author, ['identity_mode' => 'PERSONA', 'persona_id' => $persona['id']]);
        $initiator = $this->makeCanUser();
        $initiatorPersona = $this->personas->create($initiator['id'], '过客分身', 'av-3', '平静');

        $first = $this->createConversationViaHttp($initiator, 'CAN', $can['id']);
        // 同身份复用：200 且同一会话
        $second = $this->createConversationViaHttp($initiator, 'CAN', $can['id'], [], 200);
        $this->assertSame($first['id'], $second['id']);
        $this->assertSame(1, DB::table('conversations')->count());

        // 换初始身份：409（REAL → PERSONA 或换分身都一样）
        $this->postRaw($initiator, '/v1/conversations/from-content', [
            'source_type' => 'CAN',
            'source_id' => $can['id'],
            'my_identity_mode' => 'PERSONA',
            'my_persona_id' => $initiatorPersona['id'],
        ], 409);
        $this->assertSame(1, DB::table('conversations')->count());

        // 对端身份不可自选：来源内容作者是谁就是对端（无 target 参数可传）
        // 大小写归一化：大写来源 ID 与小写同一会话
        $third = $this->createConversationViaHttp($initiator, 'CAN', strtoupper($can['id']), [], 200);
        $this->assertSame($first['id'], $third['id']);
    }

    public function testDifferentSourcesAndPersonsCreateIndependentConversations(): void
    {
        $this->makeSea(1);
        $author = $this->makeCanUser();
        $can1 = $this->createCanViaHttp($author);
        $can2 = $this->createCanViaHttp($author);
        $comment = $this->postRaw($author, "/v1/cans/{$can2['id']}/comments", [
            'content' => '评论内容',
            'identity_mode' => 'REAL',
        ], 201);
        $alice = $this->makeCanUser();

        $fromCan1 = $this->createConversationViaHttp($alice, 'CAN', $can1['id']);
        $fromCan2 = $this->createConversationViaHttp($alice, 'CAN', $can2['id']);
        $fromComment = $this->createConversationViaHttp($alice, 'COMMENT', $comment['id']);
        // 同一对用户不同来源独立建聊
        $this->assertCount(3, DB::table('conversations')->get());
        $this->assertNotSame($fromCan1['id'], $fromCan2['id']);
        $this->assertNotSame($fromCan2['id'], $fromComment['id']);
        $this->assertSame('COMMENT', $fromComment['source_type']);

        // 幂等：同来源复用（评论 → 其父罐的 CAN 来源不合并）
        $this->assertSame($fromComment['id'], $this->createConversationViaHttp($alice, 'COMMENT', $comment['id'], [], 200)['id']);
    }

    public function testTwoCommentsBySameAuthorInSameCanAreIndependentSources(): void
    {
        $this->makeSea(1);
        $author = $this->makeCanUser();
        $can = $this->createCanViaHttp($author);
        $comment1 = $this->postRaw($author, "/v1/cans/{$can['id']}/comments", [
            'content' => '第一条评论',
            'identity_mode' => 'REAL',
        ], 201);
        $comment2 = $this->postRaw($author, "/v1/cans/{$can['id']}/comments", [
            'content' => '第二条评论',
            'identity_mode' => 'REAL',
        ], 201);
        $alice = $this->makeCanUser();

        // 同罐同作者的两条评论是两个独立来源：各自建聊，绝不按父罐合并复用；落库来源为评论自身 ID
        $fromComment1 = $this->createConversationViaHttp($alice, 'COMMENT', $comment1['id']);
        $fromComment2 = $this->createConversationViaHttp($alice, 'COMMENT', $comment2['id']);
        $this->assertNotSame($fromComment1['id'], $fromComment2['id']);
        $this->assertSame(2, DB::table('conversations')->count());
        $stored = DB::table('conversations')->pluck('source_id')->all();
        $this->assertEqualsCanonicalizing([$comment1['id'], $comment2['id']], $stored, 'source_id 必须是评论自身 ID');

        // 罐头来源与评论来源同样独立
        $fromCan = $this->createConversationViaHttp($alice, 'CAN', $can['id']);
        $this->assertSame(3, DB::table('conversations')->count());
        $this->assertSame($fromComment1['id'], $this->createConversationViaHttp($alice, 'COMMENT', $comment1['id'], [], 200)['id']);
        $this->assertSame($can['id'], DB::table('conversations')->where('id', $fromCan['id'])->value('source_id'));
    }

    public function testRealModeWithPersonaIdIsRejectedAtHttpBoundary(): void
    {
        $this->makeSea(1);
        $author = $this->makeCanUser();
        $can = $this->createCanViaHttp($author);
        $initiator = $this->makeCanUser();
        $persona = $this->personas->create($initiator['id'], '过客分身', 'av-3', '平静');

        // REAL 携带本人有效分身：HTTP 入口组合校验统一 400（与发罐 / 评论同口径），无会话写入
        $this->postRaw($initiator, '/v1/conversations/from-content', [
            'source_type' => 'CAN',
            'source_id' => $can['id'],
            'my_identity_mode' => 'REAL',
            'my_persona_id' => $persona['id'],
        ], 400);
        $this->assertSame(0, DB::table('conversations')->count());

        // 显式 null 合法：正常建聊
        $created = $this->createConversationViaHttp($initiator, 'CAN', $can['id'], ['my_persona_id' => null]);
        $this->assertSame('REAL', $created['me']['mode']);
        $member = DB::table('conversation_members')->where('conversation_id', $created['id'])->where('user_id', $initiator['id'])->first();
        $this->assertNull($member->persona_id, 'REAL 成员不得携带分身标识落库');
    }

    public function testSelfChatInvalidSourceAndInvisibleTargetsAreRejected(): void
    {
        $this->makeSea(1);
        $author = $this->makeCanUser();
        $can = $this->createCanViaHttp($author);
        $private = $this->createCanViaHttp($author, ['visibility' => 'PRIVATE']);

        // 禁自聊：从自己的罐头发起 400
        $this->postRaw($author, '/v1/conversations/from-content', [
            'source_type' => 'CAN',
            'source_id' => $can['id'],
            'my_identity_mode' => 'REAL',
        ], 400);

        // 不可见目标（PRIVATE 对非作者、不存在的评论、非法来源类型）统一 404
        $stranger = $this->makeCanUser();
        $this->postRaw($stranger, '/v1/conversations/from-content', [
            'source_type' => 'CAN',
            'source_id' => $private['id'],
            'my_identity_mode' => 'REAL',
        ], 404);
        $this->postRaw($stranger, '/v1/conversations/from-content', [
            'source_type' => 'COMMENT',
            'source_id' => '00000000-0000-7ccc-8000-000000000000',
            'my_identity_mode' => 'REAL',
        ], 404);
        // 不支持从内容之外来源发私聊（闪聊走独立入口，待后续里程碑）
        $this->postRaw($stranger, '/v1/conversations/from-content', [
            'source_type' => 'FLASH_MATCH',
            'source_id' => $can['id'],
            'my_identity_mode' => 'REAL',
        ], 400);

        // 参数边界：PERSONA 缺 persona_id、未知字段
        $this->postRaw($stranger, '/v1/conversations/from-content', [
            'source_type' => 'CAN',
            'source_id' => $can['id'],
            'my_identity_mode' => 'PERSONA',
        ], 400);
        $this->postRaw($stranger, '/v1/conversations/from-content', [
            'source_type' => 'CAN',
            'source_id' => $can['id'],
            'my_identity_mode' => 'REAL',
            'target_user_id' => $author['id'],
        ], 400);
    }

    public function testBlockedTargetAndMutedInitiatorAreRejected(): void
    {
        $this->makeSea(1);
        $author = $this->makeCanUser();
        $can = $this->createCanViaHttp($author);
        $initiator = $this->makeCanUser();

        // 拉黑任一方向：目标不可发起，统一 404 不区分方向
        $this->blocks->blockUsersInternal($author['id'], $initiator['id'], 'CAN', '一条罐头');
        $this->postRaw($initiator, '/v1/conversations/from-content', [
            'source_type' => 'CAN',
            'source_id' => $can['id'],
            'my_identity_mode' => 'REAL',
        ], 404);
        $this->blocks->unblock($author['id'], (string) DB::table('user_blocks')->value('id'));

        // 反向拉黑同样 404
        $block = $this->blocks->blockUsersInternal($initiator['id'], $author['id'], 'CAN', '一条罐头');
        $this->postRaw($initiator, '/v1/conversations/from-content', [
            'source_type' => 'CAN',
            'source_id' => $can['id'],
            'my_identity_mode' => 'REAL',
        ], 404);
        $this->blocks->unblock($initiator['id'], $block['id']);

        // 禁言发起方 403
        DB::table('users')->where('id', $initiator['id'])->update(['status' => 2]);
        $this->postRaw($initiator, '/v1/conversations/from-content', [
            'source_type' => 'CAN',
            'source_id' => $can['id'],
            'my_identity_mode' => 'REAL',
        ], 403);

        // 对端封禁 / 注销：新建与复用均停止入口，统一 404
        DB::table('users')->where('id', $initiator['id'])->update(['status' => 1]);
        DB::table('users')->where('id', $author['id'])->update(['status' => 3]);
        $this->postRaw($initiator, '/v1/conversations/from-content', [
            'source_type' => 'CAN',
            'source_id' => $can['id'],
            'my_identity_mode' => 'REAL',
        ], 404);
        DB::table('users')->where('id', $author['id'])->delete();
        $this->postRaw($initiator, '/v1/conversations/from-content', [
            'source_type' => 'CAN',
            'source_id' => $can['id'],
            'my_identity_mode' => 'REAL',
        ], 404);
    }

    public function testReuseFromContentRejectsBannedPeerWhileKeepingMemberHistoryReadable(): void
    {
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];
        $this->sendViaHttp($fixture['author'], $conversationId, ['body' => ['text' => '封禁前消息']]);
        $initiatorPersona = $this->createPersonaViaHttp($fixture['initiator'], '试探分身');

        // 封禁对端后：from-content 复用同身份与换身份均统一 404（不回显旧会话，也不泄露 409 冲突）
        DB::table('users')->where('id', $fixture['author']['id'])->update(['status' => 3]);
        $this->postRaw($fixture['initiator'], '/v1/conversations/from-content', [
            'source_type' => 'CAN',
            'source_id' => $fixture['can']['id'],
            'my_identity_mode' => 'REAL',
        ], 404);
        $this->postRaw($fixture['initiator'], '/v1/conversations/from-content', [
            'source_type' => 'CAN',
            'source_id' => $fixture['can']['id'],
            'my_identity_mode' => 'PERSONA',
            'my_persona_id' => $initiatorPersona['id'],
        ], 404);
        $this->assertSame(1, DB::table('conversations')->count());

        // 既有成员直读历史、已读与拉黑隔离保持原契约
        $messages = $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages");
        $this->assertSame('封禁前消息', $messages['items'][0]['body']['text']);
        $this->assertCount(1, $this->getJson($fixture['initiator'], '/v1/conversations')['items']);
        $this->postRaw($fixture['initiator'], "/v1/conversations/$conversationId/read", ['last_read_seq' => '1'], 200);

        $block = $this->blocks->blockUsersInternal($fixture['initiator']['id'], $fixture['author']['id'], 'CAN', '一条罐头');
        $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages", 404);
        $this->blocks->unblock($fixture['initiator']['id'], $block['id']);

        // 解封恢复活跃后，同身份可重新复用原会话，换身份仍 409
        DB::table('users')->where('id', $fixture['author']['id'])->update(['status' => 1]);
        $reused = $this->createConversationViaHttp($fixture['initiator'], 'CAN', $fixture['can']['id'], [], 200);
        $this->assertSame($conversationId, $reused['id']);
        $this->postRaw($fixture['initiator'], '/v1/conversations/from-content', [
            'source_type' => 'CAN',
            'source_id' => $fixture['can']['id'],
            'my_identity_mode' => 'PERSONA',
            'my_persona_id' => $initiatorPersona['id'],
        ], 409);
    }

    public function testReuseFromContentRejectsDeletedPeerWhileKeepingMemberHistoryReadable(): void
    {
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];
        $this->sendViaHttp($fixture['author'], $conversationId, ['body' => ['text' => '注销前消息']]);
        $initiatorPersona = $this->createPersonaViaHttp($fixture['initiator'], '试探分身');

        // 拉黑后对端注销（模拟 identity.user_deleted 清理拉黑、罐头继续公开）：
        // 存续成员可直读历史（对端占位「已注销用户」），但 from-content 复用入口一律 404
        $this->blocks->blockUsersInternal($fixture['initiator']['id'], $fixture['author']['id'], 'CAN', '一条罐头');
        $this->deleteUserRow($fixture['author']['id']);
        $this->blocks->cleanupForDeletedUser($fixture['author']['id']);

        $this->postRaw($fixture['initiator'], '/v1/conversations/from-content', [
            'source_type' => 'CAN',
            'source_id' => $fixture['can']['id'],
            'my_identity_mode' => 'REAL',
        ], 404);
        $this->postRaw($fixture['initiator'], '/v1/conversations/from-content', [
            'source_type' => 'CAN',
            'source_id' => $fixture['can']['id'],
            'my_identity_mode' => 'PERSONA',
            'my_persona_id' => $initiatorPersona['id'],
        ], 404);

        $messages = $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages");
        $this->assertSame('注销前消息', $messages['items'][0]['body']['text']);
        $this->assertSame('已注销用户', $messages['peer']['display_name']);
        $this->assertCount(1, $this->getJson($fixture['initiator'], '/v1/conversations')['items']);
    }

    public function testListOrdersByRecentActivityWithUnreadAndDomainBoundCursor(): void
    {
        [$author, $alice] = [$this->makeCanUser(), $this->makeCanUser()];
        $this->makeSea(1);
        $can = $this->createCanViaHttp($author);
        $conversation = $this->createConversationViaHttp($alice, 'CAN', $can['id']);

        // 空列表：另一用户看不到别人的会话
        $stranger = $this->makeCanUser();
        $this->assertSame(['items' => [], 'next_cursor' => null], $this->getJson($stranger, '/v1/conversations'));

        // 对端发言推高最近活动：会话排到列表头部，未读 +1，预览同步
        $this->sendViaHttp($author, $conversation['id'], ['body' => ['text' => '第一条消息']]);
        $this->sendViaHttp($author, $conversation['id'], ['body' => ['text' => '第二条消息']]);
        $page = $this->getJson($alice, '/v1/conversations');
        $this->assertCount(1, $page['items']);
        $item = $page['items'][0];
        $this->assertSame($conversation['id'], $item['id']);
        $this->assertSame(2, $item['unread_count'], '本人水位之后对方的 TEXT 计入未读');
        $this->assertSame('第二条消息', $item['last_msg_preview']);
        $this->assertSame('0', $item['me']['last_read_seq']);

        // 上报已读水位后未读归零，预览不变；read 返回实际生效的水位
        $readState = $this->postRaw($alice, "/v1/conversations/{$conversation['id']}/read", ['last_read_seq' => '2'], 200);
        $this->assertSame(['last_read_seq' => '2'], $readState);
        $this->postRaw($alice, "/v1/conversations/{$conversation['id']}/read", ['last_read_seq' => '1'], 200);
        $item = $this->getJson($alice, '/v1/conversations')['items'][0];
        $this->assertSame(0, $item['unread_count']);
        $this->assertSame('2', $item['me']['last_read_seq']);

        // 未知字段 / 非法游标 / 跨用户游标
        $this->postRaw($alice, "/v1/conversations/{$conversation['id']}/read", ['last_read_seq' => '2', 'extra' => 1], 400);
        $this->getJson($alice, '/v1/conversations?cursor=bm90LWEtY3Vyc29y', 400);
        $strangerPage = $this->getJson($stranger, '/v1/conversations');
        $this->assertSame([], $strangerPage['items']);

        // 多会话 + keyset 翻页：同一作者两个罐头各建一聊，发消息抬高其一
        $can2 = $this->createCanViaHttp($author);
        $conversation2 = $this->createConversationViaHttp($alice, 'CAN', $can2['id']);
        $this->sendViaHttp($author, $conversation2['id']);
        $page1 = $this->getJson($alice, '/v1/conversations?limit=1');
        $this->assertCount(1, $page1['items']);
        $this->assertNotNull($page1['next_cursor']);
        $this->assertSame($conversation2['id'], $page1['items'][0]['id'], '最近活动的会话在前');
        $page2 = $this->getJson($alice, '/v1/conversations?limit=1&cursor=' . $page1['next_cursor']);
        $this->assertSame($conversation['id'], $page2['items'][0]['id']);
        $this->assertNull($page2['next_cursor']);
        // 游标尽头（早于全部会话的时间点 + 正确查询域摘要）：空页 200 且 items 为 []
        $emptyPage = $this->getJson($alice, '/v1/conversations?cursor=' . base64_encode(json_encode([
            't' => '2020-01-01T00:00:00.000000Z',
            'id' => $conversation['id'],
            's' => 'chat:' . substr(hash('sha256', strtolower((string) $alice['id'])), 0, 16),
        ])));
        $this->assertSame(['items' => [], 'next_cursor' => null], $emptyPage);
        // 游标绑定查询域（登录者摘要）：别人的游标（chat:{stranger} 摘要或明文 UUID）不可复用
        $this->getJson($alice, '/v1/conversations?limit=1&cursor=' . base64_encode(json_encode([
            't' => '2026-12-01T00:00:00.000000Z',
            'id' => $conversation['id'],
            's' => 'chat:' . strtolower((string) $stranger['id']),
        ])), 400);
    }

    public function testSourceHiddenKeepsConversationAccessibleWhileFromContentAdjudicatesCurrentVisibility(): void
    {
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];
        $this->sendViaHttp($fixture['author'], $conversationId, ['body' => ['text' => '历史消息']]);

        // 来源罐头被作者删除：已建会话独立存在，既有成员经列表 / 消息端点照常访问
        $this->kernel()->request('DELETE', '/v1/cans/' . $fixture['can']['id'], ['token' => $fixture['author']['token']]);
        $this->assertSame(1, DB::table('cans')->where('id', $fixture['can']['id'])->where('visibility', 'DELETED')->count());
        $messages = $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages");
        $this->assertSame('历史消息', $messages['items'][0]['body']['text']);
        $this->assertCount(1, $this->getJson($fixture['initiator'], '/v1/conversations')['items']);
        $this->postRaw($fixture['initiator'], "/v1/conversations/$conversationId/read", ['last_read_seq' => '1'], 200);

        // from-content 一律按来源当前可见性裁决：删除 / 隐藏来源不可再发起（含复用），统一 404
        $this->postRaw($fixture['initiator'], '/v1/conversations/from-content', [
            'source_type' => 'CAN',
            'source_id' => $fixture['can']['id'],
            'my_identity_mode' => 'REAL',
        ], 404);
        // 换身份同样被来源可见性拦截（404 先于身份冲突）
        $initiatorPersona = $this->createPersonaViaHttp($fixture['initiator'], '过客分身');
        $this->postRaw($fixture['initiator'], '/v1/conversations/from-content', [
            'source_type' => 'CAN',
            'source_id' => $fixture['can']['id'],
            'my_identity_mode' => 'PERSONA',
            'my_persona_id' => $initiatorPersona['id'],
        ], 404);
        $this->assertSame(1, DB::table('conversations')->count());
    }

    public function testNonMemberCannotReadOrTouchConversation(): void
    {
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];
        $stranger = $this->makeCanUser();

        $this->getJson($stranger, "/v1/conversations/$conversationId/messages", 404);
        $this->sendViaHttp($stranger, $conversationId, [], 404);
        $this->postRaw($stranger, "/v1/conversations/$conversationId/read", ['last_read_seq' => '0'], 404);
        $this->postEmptyObject($stranger, "/v1/conversations/$conversationId/reveal", 404);
    }

    public function testMutedOrBannedMemberCannotSendOrReveal(): void
    {
        $this->makeSea(1);
        $author = $this->makeCanUser();
        $authorPersona = $this->personas->create($author['id'], '雾中分身', 'av-1', '迷茫');
        $can = $this->createCanViaHttp($author, ['identity_mode' => 'PERSONA', 'persona_id' => $authorPersona['id']]);
        $initiator = $this->makeCanUser();
        $conversationId = $this->createConversationViaHttp($initiator, 'CAN', $can['id'])['id'];

        // 禁言：不能发言、不能产生亮相系统消息；阅读与会话列表不受影响
        DB::table('users')->where('id', $initiator['id'])->update(['status' => 2]);
        $this->sendViaHttp($initiator, $conversationId, [], 403);
        $this->getJson($initiator, "/v1/conversations/$conversationId/messages");
        $this->postRaw($initiator, "/v1/conversations/$conversationId/read", ['last_read_seq' => '0'], 200);
        // 禁言的 PERSONA 成员（作者）不能产生亮相系统消息
        DB::table('users')->where('id', $author['id'])->update(['status' => 2]);
        $this->postEmptyObject($author, "/v1/conversations/$conversationId/reveal", 403);
        DB::table('users')->where('id', $author['id'])->update(['status' => 1]);
        $this->postEmptyObject($author, "/v1/conversations/$conversationId/reveal");
        $this->assertSame(1, DB::table('messages')->where('msg_type', 'SYSTEM_REVEAL')->count());
        // 被禁言的成员恢复后仍可正常发言
        DB::table('users')->where('id', $initiator['id'])->update(['status' => 1]);
        $this->sendViaHttp($initiator, $conversationId);

        // 软删除分身：历史保留渲染，但不再用它发送新消息
        $ephemeralPersona = $this->createPersonaViaHttp($author, '要删除的分身');
        $can2 = $this->createCanViaHttp($author, ['identity_mode' => 'PERSONA', 'persona_id' => $ephemeralPersona['id']]);
        $conversation2 = $this->createConversationViaHttp($initiator, 'CAN', $can2['id']);
        $this->kernel()->request('DELETE', '/v1/personas/' . $ephemeralPersona['id'], ['token' => $author['token']]);
        $page = $this->getJson($initiator, '/v1/conversations');
        $peer = collect($page['items'])->firstWhere('id', $conversation2['id'])['peer'];
        $this->assertSame('要删除的分身', $peer['display_name'], '软删分身历史保留删除前资料');
        // PERSONA 成员的分身已软删：发送新消息 404（历史消息保留）
        $this->sendViaHttp($author, $conversation2['id'], [], 404);
    }

    public function testDeletedPeerStopsCommunicationButKeepsHistoryPlaceheld(): void
    {
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];
        $this->sendViaHttp($fixture['author'], $conversationId, ['body' => ['text' => '对方还在']]);

        // 对端注销：作者视角历史保留，对端渲染「已注销用户」；新增通信被拒
        $this->deleteUserRow($fixture['initiator']['id']);
        $messages = $this->getJson($fixture['author'], "/v1/conversations/$conversationId/messages");
        $this->assertSame('对方还在', $messages['items'][0]['body']['text']);
        $this->sendViaHttp($fixture['author'], $conversationId, [], 404);

        // 注销方真身曾亮相时（REAL），历史对端视图显示已注销占位
        $page = $this->getJson($fixture['author'], '/v1/conversations');
        $peer = collect($page['items'])->firstWhere('id', $conversationId)['peer'];
        $this->assertSame('已注销用户', $peer['display_name']);
        $this->assertNull($peer['user_id']);
    }

    public function testCreateFromContentRateLimitsPerUser(): void
    {
        $fixture = $this->makeConversation();
        $this->flushChatRateLimits([$fixture['initiator']['id']]);
        $can = $this->createCanViaHttp($fixture['author']);

        for ($i = 0; $i < 10; $i++) {
            $this->createConversationViaHttp($fixture['initiator'], 'CAN', $can['id'], [], $i === 0 ? 201 : 200);
        }
        // 第 11 次（窗口内换新来源）429：限流按用户计数，复用同样占额度
        $can2 = $this->createCanViaHttp($fixture['author']);
        $response = $this->kernel()->request('POST', '/v1/conversations/from-content', [
            'token' => $fixture['initiator']['token'],
            'remoteIp' => '198.18.99.7',
            'json' => ['source_type' => 'CAN', 'source_id' => $can2['id'], 'my_identity_mode' => 'REAL'],
        ]);
        $this->assertSame(429, $response->status(), $response->rawBody());
        $this->assertSame(ErrorCode::RATE_LIMITED, $response->json()['code']);
    }
}
