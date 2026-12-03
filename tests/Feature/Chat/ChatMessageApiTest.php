<?php

declare(strict_types=1);

namespace tests\Feature\Chat;

use app\exception\ErrorCode;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 消息端点（真实 HTTP）：seq 可靠同步（幂等重放 / 冲突 409 / 增量与向前翻页）、
 * 已读水位单调（响应返回实际水位）、单向亮真身状态机（SYSTEM_REVEAL / 不可逆 /
 * 重复零写入并返回实际状态）、同步发送响应携带当前对端视图 / 本人水位 / 补拉位置、
 * 严格入参（十进制字符串 seq、嵌套 body 白名单、非法 UUID 404、互斥参数）与发送限流。
 */
final class ChatMessageApiTest extends ChatTestCase
{
    public function testSendTextAssignsMonotonicSeqAndReplaysIdempotently(): void
    {
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];

        // 首发 201：POST 只回原消息与序号（seq 从 1 开始，十进制字符串，sender 以 SELF / PEER 标识）
        $first = $this->sendViaHttp($fixture['initiator'], $conversationId, ['client_msg_id' => 'dup-1', 'body' => ['text' => '你好']], 201);
        $this->assertSame(['seq', 'msg_type', 'body', 'sender', 'created_at'], array_keys($first), 'POST 响应即消息白名单，不含对端视图 / 水位 / 页位置');
        $this->assertSame('1', $first['seq']);
        $this->assertSame('TEXT', $first['msg_type']);
        $this->assertSame('SELF', $first['sender']);
        $this->assertSame(['text' => '你好'], $first['body']);
        $this->assertArrayNotHasKey('client_msg_id', $first);
        $this->assertArrayNotHasKey('sender_user_id', $first);

        // 对端设备经 GET 补拉：响应携带对端白名单视图、本人身份 / 水位、last_seq 与页首尾位置
        $sync = $this->getJson($fixture['author'], "/v1/conversations/$conversationId/messages");
        $this->assertSame(['mode', 'user_id', 'display_name', 'avatar_url'], array_keys($sync['peer']));
        $this->assertSame($fixture['initiator']['id'], $sync['peer']['user_id']);
        $this->assertSame(['mode', 'persona_id', 'revealed', 'last_read_seq'], array_keys($sync['me']));
        $this->assertSame('REAL', $sync['me']['mode']);
        $this->assertTrue($sync['me']['revealed'], 'makeConversation 的作者为 REAL 成员');
        $this->assertSame('0', $sync['me']['last_read_seq']);
        $this->assertSame('1', $sync['last_seq']);
        $this->assertSame(['first_seq' => '1', 'last_seq' => '1'], $sync['page']);
        $this->assertSame('PEER', $sync['items'][0]['sender']);
        $page = $this->getJson($fixture['author'], '/v1/conversations');
        $this->assertSame(1, $page['items'][0]['unread_count']);
        $this->assertSame('你好', $page['items'][0]['last_msg_preview']);
        $this->assertSame('1', $page['items'][0]['last_seq']);
        $this->assertSame('1', (string) DB::table('conversations')->where('id', $conversationId)->value('last_seq'));

        // 幂等键按 (会话, 发送者, client_msg_id) 隔离：对端同 id 是另一条新消息
        $peerNew = $this->sendViaHttp($fixture['author'], $conversationId, ['client_msg_id' => 'dup-1', 'body' => ['text' => '你好']], 201);
        $this->assertSame('2', $peerNew['seq']);
        // 同 id 同正文重放：200 原 seq，不产生新消息
        $replay = $this->sendViaHttp($fixture['initiator'], $conversationId, ['client_msg_id' => 'dup-1', 'body' => ['text' => '你好']], 200);
        $this->assertSame('1', $replay['seq']);
        $this->assertSame(2, (int) DB::table('messages')->count());

        // 同 id 不同正文：409
        $this->sendViaHttp($fixture['initiator'], $conversationId, ['client_msg_id' => 'dup-1', 'body' => ['text' => '不一样的正文']], 409);

        // 第二条正常发送：单调 seq 继续；预览保留必要截断（≤120 字符）
        $long = str_repeat('长', 200);
        $second = $this->sendViaHttp($fixture['initiator'], $conversationId, ['body' => ['text' => $long]], 201);
        $this->assertSame('3', $second['seq']);
        $this->assertSame(mb_substr($long, 0, 120), (string) DB::table('conversations')->where('id', $conversationId)->value('last_msg_preview'));
    }

    public function testPeerDeviceSyncsIdentityChangeViaGetAfterSeqAroundReveal(): void
    {
        $fixture = $this->makePersonaConversation();
        $conversationId = $fixture['conversation']['id'];
        $author = $fixture['author'];
        $initiator = $fixture['initiator'];

        // 亮相前对端设备补拉：peer 是分身白名单（绝不出现真身标识）；先有一条消息作为增量基线
        $this->sendViaHttp($initiator, $conversationId, [], 201);
        $before = $this->getJson($initiator, "/v1/conversations/$conversationId/messages");
        $this->assertSame(['mode', 'display_name', 'avatar_code', 'mood_tag'], array_keys($before['peer']));
        $this->assertSame('雾中分身', $before['peer']['display_name']);
        $this->assertArrayNotHasKey('user_id', $before['peer']);
        $this->assertTrue($before['me']['revealed'], '发起者为 REAL 成员，创建即已亮相');
        $this->assertSame('1', $before['page']['last_seq']);

        // 作者亮相（PEER_REVEALED 帧无 ID / 身份）：对端设备凭 after_seq=页尾 补拉读到新身份
        $this->postEmptyObject($author, "/v1/conversations/$conversationId/reveal", 200);
        $after = $this->getJson($initiator, "/v1/conversations/$conversationId/messages?after_seq={$before['page']['last_seq']}");
        $this->assertSame('REAL', $after['peer']['mode']);
        $this->assertSame($author['id'], $after['peer']['user_id']);
        $this->assertSame('SYSTEM_REVEAL', $after['items'][0]['msg_type'], '补拉页包含亮相系统消息');
        $this->assertSame('2', $after['page']['first_seq']);
        $this->assertSame($after['last_seq'], $after['page']['last_seq'], '页尾即增量终点');
    }

    /**
     * 时间精度回归：appendMessage 的会话 UPDATE 走查询构造器（绑定默认秒级格式），
     * last_msg_at 必须按 Conversation 模型日期格式显式序列化——冻结含非零微秒的时刻，
     * 断言 PG 所存 conversations.last_msg_at 与 messages.created_at 是同一时间点且微秒保留
     * （游标 keyset 与同秒内最近活动排序依赖该精度）。
     */
    public function testConversationAndMessageTimestampsShareFrozenMicrosecondMoment(): void
    {
        $fixture = $this->makePersonaConversation();
        $conversationId = $fixture['conversation']['id'];
        $frozen = CarbonImmutable::parse('2026-06-01T12:30:45.123456+00:00');

        Carbon::setTestNow($frozen);
        try {
            $this->sendViaHttp($fixture['initiator'], $conversationId, [], 201);
        } finally {
            Carbon::setTestNow();
        }

        $lastMsgAt = Carbon::parse((string) DB::table('conversations')->where('id', $conversationId)->value('last_msg_at'));
        $createdAt = Carbon::parse((string) DB::table('messages')->where('conversation_id', $conversationId)->value('created_at'));
        $this->assertTrue($frozen->equalTo($lastMsgAt), 'last_msg_at 必须与冻结时刻同一时间点：' . $lastMsgAt->toISOString());
        $this->assertTrue($lastMsgAt->equalTo($createdAt), '两个时间字段必须是同一时间点');
        $this->assertSame(123456, $lastMsgAt->micro, '微秒必须保留（秒级绑定会丢精度）');
    }

    /**
     * 事务回滚回归（外层事务中止）：消息、成员亮相状态、会话水位 / 末条预览与时间、
     * afterCommit 队列副作用必须整体回滚；回滚后同幂等键重发从 seq 1 重新分配。
     */
    public function testAbortedOuterTransactionDiscardsMessageRevealAndRealtimeJobs(): void
    {
        $fixture = $this->makePersonaConversation();
        $conversationId = $fixture['conversation']['id'];
        $conversation = DB::table('conversations')->where('id', $conversationId);
        $member = DB::table('conversation_members')->where('conversation_id', $conversationId)->where('user_id', $fixture['author']['id']);
        $messages = DB::table('messages')->where('conversation_id', $conversationId);
        $originalTime = (string) $conversation->value('last_msg_at');

        DB::beginTransaction();
        try {
            $this->assertSame('1', $this->messages->sendText(strtolower($fixture['initiator']['id']), $conversationId, 'rollback-key', '待回滚文字')['view']['seq']);
            $this->assertTrue($this->messages->reveal(strtolower($fixture['author']['id']), $conversationId)['revealed']);
            $this->assertSame(2, (int) $messages->count(), '事务内消息与亮相系统消息可见');
            $this->assertSame([], $this->queuedRealtimeJobs(), 'afterCommit 在外层提交前不投递');
        } finally {
            DB::rollBack();
        }

        $this->assertSame('0', (string) $conversation->value('last_seq'), 'seq 回滚');
        $this->assertNull($conversation->value('last_msg_preview'), '预览回滚');
        $this->assertSame($originalTime, (string) $conversation->value('last_msg_at'), '末条时间回滚');
        $this->assertSame(0, (int) $member->value('identity_revealed'), '亮相状态回滚');
        $this->assertNull($member->value('revealed_at'));
        $this->assertSame(0, (int) $messages->count(), '消息回滚');
        $this->assertSame([], $this->queuedRealtimeJobs(), '回滚后无队列副作用');

        // 回滚后同幂等键重发：唯一约束行已随事务消失，seq 从 1 重新分配
        $this->assertSame('1', $this->messages->sendText(strtolower($fixture['initiator']['id']), $conversationId, 'rollback-key', '回滚后重发')['view']['seq']);
        $this->assertCount(1, $this->queuedRealtimeJobs());
        $this->flushRealtimeQueue();
    }

    public function testMessageListPagesBySeqWithDefaultLatestPageAscending(): void
    {
        // 作者为未亮相 PERSONA：末尾的亮相会推进 seq（SYSTEM_REVEAL 出站断言依赖）
        $fixture = $this->makePersonaConversation();
        $conversationId = $fixture['conversation']['id'];
        foreach (range(1, 5) as $i) {
            $this->sendViaHttp($fixture['author'], $conversationId, ['body' => ['text' => "消息$i"]]);
        }

        // 默认最近一页升序
        $default = $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages?limit=3");
        $this->assertSame(['3', '4', '5'], array_column($default['items'], 'seq'));
        $this->assertTrue($default['has_more'], '更早消息仍存在');

        // after_seq 增量（升序）
        $after = $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages?after_seq=3");
        $this->assertSame(['4', '5'], array_column($after['items'], 'seq'));
        $this->assertFalse($after['has_more']);

        // 互斥：after_seq 与 before_seq 不能同时出现
        $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages?after_seq=3&before_seq=5", 400);

        // before_seq 向前翻页（升序返回）
        $before = $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages?before_seq=4&limit=2");
        $this->assertSame(['2', '3'], array_column($before['items'], 'seq'));
        $this->assertTrue($before['has_more']);

        // SYSTEM_REVEAL 与 TEXT 一样按 seq 出站；body 是 JSON 空对象（响应原文校验对象形态）
        $this->postEmptyObject($fixture['author'], "/v1/conversations/$conversationId/reveal", 200);
        $allResponse = $this->kernel()->request('GET', "/v1/conversations/$conversationId/messages", ['token' => $fixture['initiator']['token']]);
        $all = $allResponse->json()['data'];
        $last = $all['items'][count($all['items']) - 1];
        $this->assertSame('6', $last['seq']);
        $this->assertSame('SYSTEM_REVEAL', $last['msg_type']);
        $this->assertStringContainsString('"body":{}', $allResponse->rawBody(), 'SYSTEM_REVEAL 的 body 出站为 JSON 空对象');

        // seq 入参必须是合法十进制字符串且在 PG BIGINT 范围内；数组等非法类型一律 400
        foreach (['abc', '1.5', '9223372036854775808', '-1'] as $bad) {
            $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages?after_seq=" . rawurlencode($bad), 400);
        }
        $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages?after_seq[]=1", 400);
        $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages?before_seq[]=2", 400);
        // PG BIGINT 上界是合法入参：不 400，只是其后已无消息
        $this->assertSame([], $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages?after_seq=9223372036854775807")['items']);
        $this->assertSame(['6'], array_column(
            $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages?after_seq=5")['items'],
            'seq',
        ));
    }

    public function testMalformedConversationUuidIs404NotServerError(): void
    {
        $fixture = $this->makeConversation();
        foreach (['not-a-uuid', 'zzzzzzzz-zzzz-zzzz-zzzz-zzzzzzzzzzzz'] as $badId) {
            $this->getJson($fixture['initiator'], "/v1/conversations/$badId/messages", 404);
            $this->sendViaHttp($fixture['initiator'], $badId, [], 404);
            $this->postRaw($fixture['initiator'], "/v1/conversations/$badId/read", ['last_read_seq' => '1'], 404);
            $this->postEmptyObject($fixture['initiator'], "/v1/conversations/$badId/reveal", 404);
        }
    }

    /**
     * 读序错位回归：成员快照在定位阶段读取，亮相提交落在消息页查询边界——
     * 同一响应内消息页推进到 SYSTEM_REVEAL，peer 必须已是真身（旧快照渲染会给出 PERSONA）；
     * 亮相前的响应仍按分身白名单脱敏。GET 只读、无锁，行为由分页后的成员重读保证。
     */
    public function testRevealCommittedAtMessageQueryBoundaryReflectsInSameResponse(): void
    {
        $fixture = $this->makePersonaConversation();
        $conversationId = $fixture['conversation']['id'];

        // 亮相前的响应仍脱敏：peer 为分身白名单（读序错位修复不改变白名单契约）
        $before = $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages?after_seq=0");
        $this->assertSame('PERSONA', $before['peer']['mode']);
        $this->assertSame('雾中分身', $before['peer']['display_name']);
        $this->assertArrayNotHasKey('user_id', $before['peer']);
        $this->assertArrayNotHasKey('persona_id', $before['peer']);

        $didReveal = false;
        // 定位阶段的成员快照仍是未亮相；消息页 SELECT 前亮相提交（主线程 /tmp 复现同源）
        $this->onQueryContaining('from "messages"', function () use (&$didReveal, $fixture, $conversationId): void {
            $this->messages->reveal($fixture['author']['id'], $conversationId);
            $didReveal = true;
        });

        try {
            $data = $this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages?after_seq=0");
        } finally {
            DB::purge();
        }

        $this->assertTrue($didReveal, '亮相必须提交在消息页查询边界');
        $this->assertSame('SYSTEM_REVEAL', $data['items'][0]['msg_type']);
        $this->assertSame('1', $data['page']['last_seq']);
        $this->assertSame('1', $data['last_seq']);
        $this->assertSame('REAL', $data['peer']['mode'], '同一响应的 peer 必须反映已提交的亮相');
        $this->assertSame($fixture['author']['id'], $data['peer']['user_id']);
    }

    public function testReadWatermarkIsMonotonicAndRejectsFutureSeq(): void
    {
        // 作者为未亮相 PERSONA：亮相推进 seq 后水位才能继续前进
        $fixture = $this->makePersonaConversation();
        $conversationId = $fixture['conversation']['id'];
        $this->sendViaHttp($fixture['author'], $conversationId, ['body' => ['text' => '消息一']]);
        $this->sendViaHttp($fixture['author'], $conversationId, ['body' => ['text' => '消息二']]);

        // last_read_seq 必须是十进制字符串；未来水位 400
        $this->postRaw($fixture['initiator'], "/v1/conversations/$conversationId/read", ['last_read_seq' => 1], 400);
        $this->postRaw($fixture['initiator'], "/v1/conversations/$conversationId/read", ['last_read_seq' => '3'], 400);

        // 前进生效并返回实际水位；回退请求静默成功但水位不移动
        $this->assertSame(['last_read_seq' => '2'], $this->postRaw($fixture['initiator'], "/v1/conversations/$conversationId/read", ['last_read_seq' => '2'], 200));
        $this->assertSame(['last_read_seq' => '2'], $this->postRaw($fixture['initiator'], "/v1/conversations/$conversationId/read", ['last_read_seq' => '1'], 200));

        // 亮相推进 seq 后，水位可以继续前进到新序号
        $this->postEmptyObject($fixture['author'], "/v1/conversations/$conversationId/reveal", 200);
        $this->assertSame(['last_read_seq' => '3'], $this->postRaw($fixture['initiator'], "/v1/conversations/$conversationId/read", ['last_read_seq' => '3'], 200));
    }

    public function testRevealWritesSystemMessageOnceAndFlipsPeerView(): void
    {
        $fixture = $this->makePersonaConversation();
        $author = $fixture['author'];
        $persona = $fixture['persona'];
        $initiator = $fixture['initiator'];
        $conversation = $fixture['conversation'];

        // 亮相：作者（未亮相 PERSONA）本人单向、不可逆；单事务写 identity_revealed + SYSTEM_REVEAL
        $state = $this->postEmptyObject($author, "/v1/conversations/{$conversation['id']}/reveal", 200);
        $this->assertTrue($state['revealed']);
        $this->assertNotNull($state['revealed_at']);
        $row = DB::table('conversation_members')
            ->where('conversation_id', $conversation['id'])
            ->where('user_id', $author['id'])
            ->first();
        $this->assertSame(1, (int) $row->identity_revealed);
        $this->assertNotNull($row->revealed_at);
        $systemMessage = DB::table('messages')
            ->where('conversation_id', $conversation['id'])
            ->where('msg_type', 'SYSTEM_REVEAL')
            ->first();
        $this->assertSame('1', (string) $systemMessage->seq);
        $this->assertSame($author['id'], $systemMessage->sender_user_id, '系统亮相消息的发送者是亮相者本人');
        $this->assertSame('{}', (string) $systemMessage->body);
        $this->assertNull($systemMessage->client_msg_id);
        $this->assertSame('1', (string) DB::table('conversations')->where('id', $conversation['id'])->value('last_seq'));
        // 系统消息使用固定文案作为末条预览
        $this->assertSame('亮出了真身', (string) DB::table('conversations')->where('id', $conversation['id'])->value('last_msg_preview'));

        // 重复亮相 200 不再写（无新 seq、无新消息），响应返回实际状态
        $repeat = $this->postEmptyObject($author, "/v1/conversations/{$conversation['id']}/reveal", 200);
        $this->assertTrue($repeat['revealed']);
        $this->assertSame($state['revealed_at'], $repeat['revealed_at']);
        $this->assertSame(1, (int) DB::table('messages')->count());
        $this->assertSame('1', (string) DB::table('conversations')->where('id', $conversation['id'])->value('last_seq'));

        // 发起者视角切换为真身白名单（含 user_id / display_name / avatar_url）
        $page = $this->getJson($initiator, '/v1/conversations');
        $peer = $page['items'][0]['peer'];
        $this->assertSame(['mode', 'user_id', 'display_name', 'avatar_url'], array_keys($peer));
        $this->assertSame('REAL', $peer['mode']);
        $this->assertSame($author['id'], $peer['user_id']);

        // 发起者是 REAL 成员：创建即已亮相，重复调用也是 200 零写入
        $this->postEmptyObject($initiator, "/v1/conversations/{$conversation['id']}/reveal", 200);
        $this->assertSame(1, (int) DB::table('messages')->count());
    }

    public function testSendValidationBoundariesAndSensitiveWords(): void
    {
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];

        // 正文边界：2000 可见字符放行、2001 拒绝、空 / 缺 body.text / 嵌套多余字段 / 非法类型 / 超长幂等键拒绝
        $this->sendViaHttp($fixture['initiator'], $conversationId, ['body' => ['text' => str_repeat('好', 2000)]], 201);
        $this->sendViaHttp($fixture['initiator'], $conversationId, ['body' => ['text' => str_repeat('好', 2001)]], 400);
        $this->sendViaHttp($fixture['initiator'], $conversationId, ['body' => ['text' => '']], 400);
        $this->sendViaHttp($fixture['initiator'], $conversationId, ['body' => []], 400);
        $this->sendViaHttp($fixture['initiator'], $conversationId, ['body' => ['text' => 'ok', 'extra' => '多余字段']], 400);
        $this->sendViaHttp($fixture['initiator'], $conversationId, ['body' => ['text' => 'ok'], 'msg_type' => 'IMAGE'], 400);
        $this->sendViaHttp($fixture['initiator'], $conversationId, ['body' => ['text' => 'ok'], 'extra' => 1], 400);
        $this->sendViaHttp($fixture['initiator'], $conversationId, ['client_msg_id' => str_repeat('长', 65)], 400);

        // 敏感词 400 CONTENT_BLOCKED（事务外初筛，不落库）
        $this->postRaw($fixture['initiator'], "/v1/conversations/$conversationId/messages", [
            'client_msg_id' => 'sensitive-1',
            'msg_type' => 'TEXT',
            'body' => ['text' => '办证请联系'],
        ], 400);
        $this->assertSame(1, (int) DB::table('messages')->count());
    }

    public function testSendRateLimitsPerUserAt60PerMinute(): void
    {
        $fixture = $this->makeConversation();
        $conversationId = $fixture['conversation']['id'];
        $this->flushChatRateLimits([$fixture['initiator']['id']], 'send');

        for ($i = 0; $i < 60; $i++) {
            $this->sendViaHttp($fixture['initiator'], $conversationId, [], 201);
        }
        $response = $this->kernel()->request('POST', "/v1/conversations/$conversationId/messages", [
            'token' => $fixture['initiator']['token'],
            'remoteIp' => '198.18.99.7',
            'json' => ['client_msg_id' => 'over-limit', 'msg_type' => 'TEXT', 'body' => ['text' => '第 61 条']],
        ]);
        $this->assertSame(429, $response->status(), $response->rawBody());
        $this->assertSame(ErrorCode::RATE_LIMITED, $response->json()['code']);
        $this->assertSame(60, (int) DB::table('messages')->count());
    }

    public function testMessageViewsNeverLeakUnderlyingIdentity(): void
    {
        // 未亮相分身对端：GET 全响应（含 peer / me 上下文）绝不出现底层用户或分身标识
        $fixture = $this->makePersonaConversation();
        $conversationId = $fixture['conversation']['id'];
        $this->sendViaHttp($fixture['author'], $conversationId);
        $raw = json_encode($this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages"), JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString($fixture['author']['id'], $raw, '分身对端的真身 user_id 绝不出站');
        $this->assertStringNotContainsString($fixture['persona']['id'], $raw, 'persona_id 绝不出站');
        $this->assertStringNotContainsString('sender_user_id', $raw);
        $this->assertStringNotContainsString('scoped_token', $raw);
        $this->assertStringContainsString('"mode":"PERSONA"', $raw, '对端以分身白名单出站');

        // 亮相后：对端视图切换为真身白名单，user_id 才合法出现
        $this->postEmptyObject($fixture['author'], "/v1/conversations/$conversationId/reveal", 200);
        $revealed = json_encode($this->getJson($fixture['initiator'], "/v1/conversations/$conversationId/messages"), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString($fixture['author']['id'], $revealed, '已亮相对端的真身 user_id 合法出站');
        $this->assertStringNotContainsString('sender_user_id', $revealed);
    }
}
