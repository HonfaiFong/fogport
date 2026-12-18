<?php

declare(strict_types=1);

namespace tests\Feature\Chat;

use app\support\UuidV7;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;
use tests\Support\IdentityTestApp;

/**
 * M10 私聊增强迁移在真实 PostgreSQL 16 上的契约：
 * - conversation_members 的 pinned_at / archived_at 可空列、置顶归档互斥 CHECK 与置顶部分索引；
 * - messages 的 recalled_at / recall_seq 成对 CHECK、撤回类型白名单（TEXT / IMAGE，IMAGE 为 M9
 *   前向兼容）、SYSTEM_RECALL 类型白名单与客户端消息幂等键精确语义（含既有复合外键与唯一约束保持）；
 * - 从 M8 头（20261217010000）升级、回滚、重放；带真实撤回数据的降级被恢复的旧 CHECK 拒绝
 *   （整体回滚，结构数据完整）；
 * - 真实多会话长历史样本（含长历史高水位少未读与无关用户消息，断言非空真实行数）下的未读汇总
 *   与置顶分页参数化 EXPLAIN (ANALYZE, BUFFERS)：置顶分页断言按部分索引序扫描且无额外 Sort；
 *   未读汇总断言真实 SQL 聚合恰好返回一行。扫描量 / 耗时属规模相关性能验收，不设 CI 门槛
 *   （shared hit + read 为累计访问次数，无与物理页数挂钩的通用上界，也不假设大样本必然切换索引）。
 */
final class ChatEnhancementMigrationTest extends ChatTestCase
{
    private const int M8_VERSION = 20261217010000;

    /** EXPLAIN 样本规模：300 常规会话 × 10 消息（偶数 seq 为对端发送），置顶 30 / 归档 5，未读水位 4 */
    private const int SAMPLE_CONVERSATIONS = 300;

    private const int SAMPLE_MESSAGES = 10;

    private const int SAMPLE_READ_SEQ = 4;

    private const int SAMPLE_PINNED = 30;

    private const int SAMPLE_ARCHIVED = 5;

    /** 长历史高水位会话：100 条对端消息、水位 98 → 每会话仅 2 条未读（验证少未读不放大扫描） */
    private const int LONG_HISTORY_CONVERSATIONS = 20;

    private const int LONG_HISTORY_MESSAGES = 100;

    private const int LONG_HISTORY_READ_SEQ = 98;

    /** 无关用户会话样本：与本人无任何成员交集（正确性验证未读只归属本人会话） */
    private const int UNRELATED_CONVERSATIONS = 40;

    private const int UNRELATED_MESSAGES = 10;

    protected function setUp(): void
    {
        IdentityTestApp::boot();
        self::resetSchema();
        parent::setUp();
    }

    public function testFreshDatabaseCreatesPreferenceAndRecallSchema(): void
    {
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());

        // 成员偏好：可空列、互斥 CHECK、置顶部分索引（既有用户成员索引保持不变）
        $this->assertSame('YES', self::memberColumnNullable('pinned_at'));
        $this->assertSame('YES', self::memberColumnNullable('archived_at'));
        $this->assertSame(1, self::checkConstraintCount('conversation_members', 'ck_conversation_members_pin_archive_mutex'));
        $this->assertSame(1, self::indexCount('idx_conversation_members_user_pinned'));
        $this->assertStringContainsString('(user_id, pinned_at DESC, conversation_id DESC)', self::indexDefinition('idx_conversation_members_user_pinned'));
        $this->assertStringContainsString('WHERE (pinned_at IS NOT NULL)', self::indexDefinition('idx_conversation_members_user_pinned'));
        $this->assertSame(1, self::indexCount('idx_conversation_members_user_conversation'));

        // 消息撤回：可空列、成对 CHECK、类型白名单、SYSTEM_RECALL 类型与幂等键精确语义
        $this->assertSame('YES', self::messageColumnNullable('recalled_at'));
        $this->assertSame('YES', self::messageColumnNullable('recall_seq'));
        $this->assertSame(1, self::checkConstraintCount('messages', 'ck_messages_recall_pair'));
        $this->assertSame(1, self::checkConstraintCount('messages', 'ck_messages_recall_type'));
        $this->assertSame(1, self::checkConstraintCount('messages', 'ck_messages_msg_type'));
        $this->assertSame(1, self::checkConstraintCount('messages', 'ck_messages_client_msg_required'));
        // 既有复合外键与两条唯一约束保持不变
        $this->assertSame(1, self::foreignKeyCount('messages'));
        $this->assertSame(1, self::indexCount('uk_messages_conversation_seq'));
        $this->assertSame(1, self::indexCount('uk_messages_client_msg_id'));
    }

    public function testPreferenceAndRecallConstraintsRejectInvalidRows(): void
    {
        [$userA, $userB] = [$this->makeCanUser()['id'], $this->makeCanUser()['id']];
        $conversationId = UuidV7::generate();
        DB::table('conversations')->insert([
            'id' => $conversationId,
            'source_type' => 'CAN',
            'source_id' => UuidV7::generate(),
            'pair_key' => 'CAN:' . UuidV7::generate() . ":$userA|$userB",
            'last_msg_at' => '2026-12-01 00:00:00+00',
            'created_at' => '2026-12-01 00:00:00+00',
        ]);
        $insertMember = static fn (array $overrides): bool => DB::table('conversation_members')->insert(array_merge([
            'conversation_id' => $conversationId,
            'user_id' => $userA,
            'initial_mode' => 'REAL',
            'identity_revealed' => true,
            'revealed_at' => '2026-12-01 00:00:00+00',
        ], $overrides));
        $this->assertTrue($insertMember([]));
        $this->assertTrue($insertMember(['user_id' => $userB]));

        // 旧数据默认全 NULL（普通会话）；互斥约束拒绝同时置顶与归档
        $plain = DB::table('conversation_members')->where('user_id', $userA)->first();
        $this->assertNull($plain->pinned_at);
        $this->assertNull($plain->archived_at);
        try {
            $insertMember(['user_id' => UuidV7::generate(), 'pinned_at' => '2026-12-02 00:00:00+00', 'archived_at' => '2026-12-02 00:00:00+00']);
            $this->fail('约束缺失，同时置顶与归档竟然写入成功');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
        $this->assertTrue($insertMember(['user_id' => UuidV7::generate(), 'pinned_at' => '2026-12-02 00:00:00.123456+00']), '单独置顶必须可写入');
        $this->assertTrue($insertMember(['user_id' => UuidV7::generate(), 'archived_at' => '2026-12-02 00:00:00+00']), '单独归档必须可写入');

        $seq = (int) DB::table('messages')->where('conversation_id', $conversationId)->max('seq');
        $insertMessage = static fn (array $overrides): bool => DB::table('messages')->insert(array_merge([
            'id' => UuidV7::generate(),
            'conversation_id' => $conversationId,
            'seq' => $seq + 1,
            'sender_user_id' => $userA,
            'msg_type' => 'TEXT',
            'body' => '{"text":"hi"}',
            'client_msg_id' => 'recall-probe-' . UuidV7::generate(),
            'created_at' => '2026-12-01 00:00:00+00',
        ], $overrides));
        $this->assertTrue($insertMessage([]));
        $targetSeq = $seq + 1;

        foreach ([
            'recall_seq 缺失' => ['recalled_at' => '2026-12-01 01:00:00+00'],
            'recalled_at 缺失' => ['recall_seq' => $targetSeq + 2],
            'recall_seq 不大于 seq' => ['recalled_at' => '2026-12-01 01:00:00+00', 'recall_seq' => $targetSeq],
            'SYSTEM_REVEAL 不可撤回' => ['msg_type' => 'SYSTEM_REVEAL', 'client_msg_id' => null, 'body' => '{}', 'recalled_at' => '2026-12-01 01:00:00+00', 'recall_seq' => $targetSeq + 2],
            'SYSTEM_RECALL 携带幂等键' => ['msg_type' => 'SYSTEM_RECALL', 'body' => '{"target_seq":"1"}'],
            '未知新类型' => ['msg_type' => 'STICKER'],
        ] as $label => $overrides) {
            try {
                $insertMessage($overrides + ['id' => UuidV7::generate(), 'seq' => ++$seq]);
                $this->fail("约束缺失，「{$label}」竟然写入成功");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        // 合法形态：TEXT 成对撤回标记；SYSTEM_RECALL 控制消息必须无幂等键
        $this->assertTrue($insertMessage(['id' => UuidV7::generate(), 'seq' => ++$seq, 'recalled_at' => '2026-12-01 01:00:00.654321+00', 'recall_seq' => $seq + 1, 'body' => '{}']));
        $this->assertTrue($insertMessage(['id' => UuidV7::generate(), 'seq' => ++$seq, 'msg_type' => 'SYSTEM_RECALL', 'client_msg_id' => null, 'body' => '{"target_seq":"' . $targetSeq . '"}']));
    }

    public function testUpgradesFromM8HeadRollsBackCleanlyAndReplays(): void
    {
        // 从 M8 头回滚：本次列 / CHECK / 索引全部消失，既有结构不受影响
        self::rollbackTo(self::M8_VERSION);
        $this->assertSame(self::M8_VERSION, self::phinxVersion());
        $this->assertSame(0, self::columnCount('conversation_members', 'pinned_at'));
        $this->assertSame(0, self::columnCount('conversation_members', 'archived_at'));
        $this->assertSame(0, self::columnCount('messages', 'recalled_at'));
        $this->assertSame(0, self::columnCount('messages', 'recall_seq'));
        $this->assertSame(0, self::indexCount('idx_conversation_members_user_pinned'));
        foreach (['ck_messages_recall_pair', 'ck_messages_recall_type', 'ck_conversation_members_pin_archive_mutex'] as $constraint) {
            $this->assertSame(0, self::anyCheckConstraintCount($constraint), "$constraint 应随回滚删除");
        }

        // 重放升级至 M10 头
        self::migrate();
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());
        $this->assertSame(1, self::columnCount('conversation_members', 'pinned_at'));
        $this->assertSame(1, self::columnCount('messages', 'recalled_at'));
        $this->assertSame(1, self::indexCount('idx_conversation_members_user_pinned'));
    }

    /**
     * 真实多会话长历史样本：300 常规会话 × 10 消息（偶数 seq 为对端发送，本人水位 4 → 每会话
     * 未读 3 条）+ 20 个长历史高水位会话（100 条对端消息、水位 98 → 每会话仅 2 条未读）+
     * 40 个无关用户会话（与本人无成员交集）；置顶 30（占本人成员域约 5%）、归档 5。
     * 数据正确性：三类未读数精确一致（高水位少未读与无关用户样本均不计入本人未读）。
     * 计划断言（真实游标 / 真实 SQL 执行参数化 EXPLAIN (ANALYZE, BUFFERS)）：置顶深页按
     * 置顶部分索引序扫描、无额外 Sort；未读汇总真实聚合恰好返回一行。扫描量与耗时为规模相关
     * 性能验收（CI 不设硬门槛，不假设大样本必然切换索引），按 M10-12 在独立隔离 PG 一次性核实。
     */
    public function testUnreadSummaryAndPinnedPlansOnRealSamples(): void
    {
        $viewer = self::seedConversationSamples();

        $summary = $this->conversations->unreadSummary($viewer);
        // 常规每会话未读 3（seq 5..10 的偶数）+ 长历史每会话未读 2（seq 99..100）：断言真实非空样本下的精确一致
        $expectedTotal = self::SAMPLE_CONVERSATIONS * 3 + self::LONG_HISTORY_CONVERSATIONS * 2;
        $this->assertSame($expectedTotal, $summary['total'], json_encode($summary));
        $this->assertSame(self::SAMPLE_CONVERSATIONS + self::LONG_HISTORY_CONVERSATIONS, $summary['unread_conversations']);
        $this->assertSame(self::SAMPLE_ARCHIVED * 3, $summary['archived_unread'], '归档未读必须是 total 的子集小计');

        // 置顶列表：30 条样本按 (pinned_at DESC, conversation_id DESC) 倒序即 30..1
        $allPinned = $this->conversations->listPinned($viewer, 50);
        $this->assertCount(self::SAMPLE_PINNED, $allPinned['items'], '置顶列表应真实返回 30 条');
        $this->assertNull($allPinned['next_cursor']);
        $this->assertSame(self::sampleConversationId(30), $allPinned['items'][0]['id'], json_encode(array_slice(array_column($allPinned['items'], 'id'), 0, 3)));
        $this->assertSame(self::sampleConversationId(1), $allPinned['items'][29]['id']);
        $this->assertTrue($allPinned['items'][0]['me']['pinned']);
        $this->assertFalse($allPinned['items'][0]['me']['archived']);

        // 置顶深页（真实中间页游标）：首页 10 条后翻页，服务层断言真实满页 10 条
        $firstPage = $this->conversations->listPinned($viewer, 10);
        $this->assertCount(10, $firstPage['items'], json_encode(array_column($firstPage['items'], 'id')));
        $this->assertNotNull($firstPage['next_cursor']);
        $deepPage = $this->conversations->listPinned($viewer, 10, $firstPage['next_cursor']);
        $this->assertCount(10, $deepPage['items'], json_encode(array_column($deepPage['items'], 'id')));
        $this->assertSame(
            array_slice(array_column($allPinned['items'], 'id'), 10, 10),
            array_column($deepPage['items'], 'id'),
            '深页必须与全序中第 11..20 位严格一致',
        );

        // 服务实际生成的深页 SQL 捕获后参数化 EXPLAIN：按部分索引序扫描、无额外 Sort
        $pinnedPlan = self::explainCaptured(
            fn (): array => $this->conversations->listPinned($viewer, 10, $firstPage['next_cursor']),
            'order by "mine"."pinned_at" desc',
        );
        $this->assertStringContainsString('idx_conversation_members_user_pinned', $pinnedPlan, $pinnedPlan);
        $this->assertStringNotContainsString('Sort Key', $pinnedPlan, $pinnedPlan);
        $this->assertStringContainsString('Buffers', $pinnedPlan, $pinnedPlan);

        // 未读汇总：单条聚合 SQL 真实执行（谓词与逐会话计数共用唯一实现；无 N+1 由
        // ChatUnreadTest 的查询次数恒定用例守住）。CI 只保留正确性与稳定断言：聚合恰好
        // 返回一行，EXPLAIN (ANALYZE, BUFFERS) 计划全文保留在失败输出中作诊断证据。
        // 扫描量与耗时属规模相关性能验收，不设 CI 门槛：shared hit + read 是累计访问
        // 次数，索引扫描 / 嵌套循环下同一页会被重复访问，不存在与物理页数挂钩的通用
        // 硬上界；也不假设规模扩大必然切换索引。M10-12 结论在独立隔离 PG 以大样本
        // 一次性核实（长历史高水位少未读 + 大量无关用户，EXPLAIN JSON：单遍哈希扫描
        // 25.9ms、无 temp 溢出、未加索引或缓存），需要时按同样方式复测。
        $unreadPlan = self::explainCaptured(fn (): array => $this->conversations->unreadSummary($viewer), 'count(distinct');
        $this->assertStringContainsString('Buffers', $unreadPlan, $unreadPlan);
        $this->assertSame(1, self::planTopActualRows($unreadPlan), "聚合必须恰好返回一行：\n$unreadPlan");
    }

    /** 带真实撤回数据的降级被恢复的旧 CHECK 拒绝：整体回滚，M10 结构与撤回数据原样保留 */
    public function testDowngradeWithRealRecallDataIsRefusedAndStructureDataStayIntact(): void
    {
        [$userA, $userB] = [$this->makeCanUser()['id'], $this->makeCanUser()['id']];
        $conversationId = UuidV7::generate();
        DB::table('conversations')->insert([
            'id' => $conversationId,
            'source_type' => 'CAN',
            'source_id' => UuidV7::generate(),
            'pair_key' => 'CAN:' . UuidV7::generate() . ":{$userA}|{$userB}",
            'last_seq' => 2,
            'last_msg_preview' => '撤回了一条消息',
            'last_msg_at' => '2026-12-01 00:00:00+00',
            'created_at' => '2026-12-01 00:00:00+00',
        ]);
        foreach ([[$userA, 'REAL'], [$userB, 'REAL']] as [$userId, $mode]) {
            DB::table('conversation_members')->insert([
                'conversation_id' => $conversationId,
                'user_id' => $userId,
                'initial_mode' => $mode,
                'identity_revealed' => true,
                'revealed_at' => '2026-12-01 00:00:00+00',
                'pinned_at' => $userId === $userA ? '2026-12-01 01:00:00+00' : null,
            ]);
        }
        // 已撤回原行：原文落库清空、成对撤回标记指向控制 seq
        DB::table('messages')->insert([
            'id' => UuidV7::generate(),
            'conversation_id' => $conversationId,
            'seq' => 1,
            'sender_user_id' => $userA,
            'msg_type' => 'TEXT',
            'body' => '{}',
            'client_msg_id' => 'recall-downgrade-original',
            'recalled_at' => '2026-12-01 00:01:00+00',
            'recall_seq' => 2,
            'created_at' => '2026-12-01 00:00:30+00',
        ]);
        DB::table('messages')->insert([
            'id' => UuidV7::generate(),
            'conversation_id' => $conversationId,
            'seq' => 2,
            'sender_user_id' => $userA,
            'msg_type' => 'SYSTEM_RECALL',
            'body' => '{"target_seq":"1"}',
            'created_at' => '2026-12-01 00:01:00+00',
        ]);

        // 降级到 M8：恢复的旧 ck_messages_msg_type 不含 SYSTEM_RECALL（且旧幂等键语义
        // 要求控制消息带 client_msg_id），存量撤回数据被拒绝，down() 整体失败
        // （Phinx 自有 PDO 适配器：失败以原生 PDOException 冒泡，SQLSTATE 23514 = CHECK violation）
        try {
            self::rollbackTo(self::M8_VERSION);
            self::fail('带真实撤回数据的降级必须被旧 CHECK 拒绝');
        } catch (PDOException $e) {
            $this->assertSame('23514', $e->getCode(), $e->getMessage());
            $this->assertStringContainsString('ck_messages_msg_type', $e->getMessage(), $e->getMessage());
        }

        // Phinx 事务回滚：版本仍处 M10 头，列 / CHECK / 部分索引俱在，撤回数据与偏好原样
        $this->assertSame(20261218010000, self::phinxVersion());
        $this->assertSame(1, self::columnCount('messages', 'recalled_at'));
        $this->assertSame(1, self::columnCount('messages', 'recall_seq'));
        $this->assertSame(1, self::columnCount('conversation_members', 'pinned_at'));
        $this->assertSame(1, self::checkConstraintCount('messages', 'ck_messages_recall_pair'));
        $this->assertSame(1, self::checkConstraintCount('messages', 'ck_messages_recall_type'));
        $this->assertSame(1, self::checkConstraintCount('messages', 'ck_messages_msg_type'));
        $this->assertSame(1, self::indexCount('idx_conversation_members_user_pinned'));
        $original = DB::table('messages')->where('conversation_id', $conversationId)->where('seq', 1)->first();
        $this->assertNotNull($original->recalled_at);
        $this->assertSame('2', (string) $original->recall_seq);
        $control = DB::table('messages')->where('conversation_id', $conversationId)->where('msg_type', 'SYSTEM_RECALL')->first();
        $this->assertSame(['target_seq' => '1'], json_decode((string) $control->body, true), 'jsonb 落库规范化格式，按解码值断言');
        $this->assertSame(1, DB::table('conversation_members')->where('conversation_id', $conversationId)->whereNotNull('pinned_at')->count());
        self::migrate();
    }

    /** 播种常规 300 × 10 + 长历史 20 × 100 + 无关用户 40 × 10 的真实样本，返回本人 viewer ID */
    private static function seedConversationSamples(): string
    {
        self::$sampleConversationIds = [];
        $viewer = UuidV7::generate();
        $peer = UuidV7::generate();

        $conversationRows = [];
        $memberRows = [];
        $messageRows = [];

        // 常规会话：偶数 seq 由对端发送，本人水位 4 → 每会话未读为 seq 6 / 8 / 10 共 3 条
        for ($i = 1; $i <= self::SAMPLE_CONVERSATIONS; $i++) {
            $senders = [];
            for ($seq = 1; $seq <= self::SAMPLE_MESSAGES; $seq++) {
                $senders[$seq] = $seq % 2 === 0 ? $peer : $viewer;
            }
            self::$sampleConversationIds[$i] = self::appendSampleRows(
                $conversationRows, $memberRows, $messageRows,
                sprintf('2026-12-01 10:%02d:%02d.%06d+00', intdiv($i, 60), $i % 60, $i * 1000),
                "样本预览 #$i",
                [$viewer => self::SAMPLE_READ_SEQ, $peer => 0],
                $senders,
            );
        }
        // 长历史高水位：100 条全部由对端发送、本人水位 98 → 每会话仅 seq 99 / 100 共 2 条未读
        // （验证少未读会话不放大扫描量）
        $longHistoryOffset = self::SAMPLE_CONVERSATIONS;
        for ($i = 1; $i <= self::LONG_HISTORY_CONVERSATIONS; $i++) {
            $senders = [];
            for ($seq = 1; $seq <= self::LONG_HISTORY_MESSAGES; $seq++) {
                $senders[$seq] = $peer;
            }
            self::$sampleConversationIds[$longHistoryOffset + $i] = self::appendSampleRows(
                $conversationRows, $memberRows, $messageRows,
                sprintf('2026-12-01 11:%02d:%02d.%06d+00', intdiv($i, 60), $i % 60, $i * 1000),
                '长历史样本',
                [$viewer => self::LONG_HISTORY_READ_SEQ, $peer => 0],
                $senders,
            );
        }
        // 无关用户样本：与本人无任何成员交集（未读汇总不得触及）
        for ($i = 1; $i <= self::UNRELATED_CONVERSATIONS; $i++) {
            $first = UuidV7::generate();
            $second = UuidV7::generate();
            $senders = [];
            for ($seq = 1; $seq <= self::UNRELATED_MESSAGES; $seq++) {
                $senders[$seq] = $seq % 2 === 0 ? $first : $second;
            }
            self::appendSampleRows(
                $conversationRows, $memberRows, $messageRows,
                sprintf('2026-12-01 12:%02d:%02d.%06d+00', intdiv($i, 60), $i % 60, $i * 1000),
                '无关用户样本',
                [$first => 0, $second => 0],
                $senders,
            );
        }
        // 置顶 30（常规会话序号 1..30，pinned_at 随序号递增）；归档 5（常规末尾 5 个，与置顶互斥）。
        // 成员按传入顺序两两落库，本人成员行固定在每会话组的首位（组基址 i * 2 - 2）
        for ($i = 1; $i <= self::SAMPLE_PINNED; $i++) {
            $memberRows[$i * 2 - 2]['pinned_at'] = sprintf('2026-12-01 13:%02d:00.000001+00', $i);
        }
        for ($i = self::SAMPLE_CONVERSATIONS - self::SAMPLE_ARCHIVED + 1; $i <= self::SAMPLE_CONVERSATIONS; $i++) {
            $memberRows[$i * 2 - 2]['archived_at'] = '2026-12-01 14:00:00+00';
        }
        foreach (array_chunk($conversationRows, 300) as $chunk) {
            DB::table('conversations')->insert($chunk);
        }
        foreach (array_chunk($memberRows, 300) as $chunk) {
            DB::table('conversation_members')->insert($chunk);
        }
        foreach (array_chunk($messageRows, 500) as $chunk) {
            DB::table('messages')->insert($chunk);
        }
        DB::statement('ANALYZE conversations');
        DB::statement('ANALYZE conversation_members');
        DB::statement('ANALYZE messages');

        return $viewer;
    }

    /**
     * 追加一组会话样本的 conversation / member / message 行（成员按传入顺序两两落库，
     * 键为 user_id 的成员携带本人水位），返回会话 ID。
     *
     * @param array<string, int> $members userId => last_read_seq
     * @param array<int, string> $senders seq => senderUserId
     */
    private static function appendSampleRows(
        array &$conversationRows,
        array &$memberRows,
        array &$messageRows,
        string $lastMsgAt,
        string $preview,
        array $members,
        array $senders,
    ): string {
        $conversationId = UuidV7::generate();
        [$userA, $userB] = array_keys($members);
        [$min, $max] = strcasecmp($userA, $userB) <= 0 ? [$userA, $userB] : [$userB, $userA];
        $conversationRows[] = [
            'id' => $conversationId,
            'source_type' => 'CAN',
            'source_id' => UuidV7::generate(),
            'pair_key' => "CAN:" . UuidV7::generate() . ":$min|$max",
            'last_seq' => count($senders),
            'last_msg_preview' => $preview,
            'last_msg_at' => $lastMsgAt,
            'created_at' => '2026-12-01 09:00:00+00',
        ];
        foreach ($members as $userId => $readSeq) {
            $memberRows[] = [
                'conversation_id' => $conversationId,
                'user_id' => $userId,
                'initial_mode' => 'REAL',
                'identity_revealed' => true,
                'revealed_at' => '2026-12-01 09:00:00+00',
                'last_read_seq' => $readSeq,
                'pinned_at' => null,
                'archived_at' => null,
            ];
        }
        foreach ($senders as $seq => $senderUserId) {
            $messageRows[] = [
                'id' => UuidV7::generate(),
                'conversation_id' => $conversationId,
                'seq' => $seq,
                'sender_user_id' => $senderUserId,
                'msg_type' => 'TEXT',
                'body' => json_encode(['text' => "样本消息 $seq"], JSON_UNESCAPED_UNICODE),
                'client_msg_id' => "seed-{$conversationId}-{$seq}",
                'created_at' => sprintf('2026-12-01 10:00:%02d.%06d+00', $seq % 60, ($seq * 1000) % 1000000),
            ];
        }

        return $conversationId;
    }

    /** 播种期按序登记的会话 ID：键为样本序号（1..N） */
    private static array $sampleConversationIds = [];

    private static function sampleConversationId(int $index): string
    {
        return self::$sampleConversationIds[$index];
    }

    /**
     * 捕获服务调用产生的目标 SQL（按片段匹配）并执行参数化 EXPLAIN (ANALYZE, BUFFERS)。
     *
     * @throws QueryException
     */
    private static function explainCaptured(callable $serviceCall, string $fragment): string
    {
        $connection = DB::connection();
        $connection->enableQueryLog();
        try {
            $serviceCall();
            $log = $connection->getQueryLog();
        } finally {
            $connection->flushQueryLog();
            $connection->disableQueryLog();
        }
        $entry = null;
        foreach (array_reverse($log) as $candidate) {
            if (str_contains($candidate['query'], $fragment)) {
                $entry = $candidate;
                break;
            }
        }
        if ($entry === null) {
            self::fail("查询日志中未找到包含「{$fragment}」的 SQL");
        }

        return implode("\n", array_map(
            static fn (object $row): string => (string) $row->{'QUERY PLAN'},
            DB::select('EXPLAIN (ANALYZE, BUFFERS) ' . $entry['query'], $entry['bindings']),
        ));
    }

    /**
     * 从 EXPLAIN (ANALYZE, BUFFERS) 文本提取顶层节点实际返回行数
     * （PG 16 格式 `(actual time=.. rows=N loops=..)`，首个节点行即计划根）。
     */
    private static function planTopActualRows(string $plan): int
    {
        foreach (explode("\n", $plan) as $line) {
            if (preg_match('/\(actual[^\)]*?rows=(\d+)/', $line, $matches) === 1) {
                return (int) $matches[1];
            }
        }
        self::fail("执行计划缺少 actual rows：\n$plan");
    }

    /** 任意 schema 下同名 CHECK 约束计数（0 / 1） */
    private static function anyCheckConstraintCount(string $name): int
    {
        return DB::table('information_schema.table_constraints')
            ->where('constraint_type', 'CHECK')->where('constraint_schema', 'public')
            ->where('constraint_name', $name)
            ->count();
    }

    private static function memberColumnNullable(string $column): string
    {
        $row = DB::table('information_schema.columns')
            ->where('table_schema', 'public')->where('table_name', 'conversation_members')->where('column_name', $column)
            ->first();

        return $row === null ? 'MISSING' : (string) $row->is_nullable;
    }

    private static function messageColumnNullable(string $column): string
    {
        $row = DB::table('information_schema.columns')
            ->where('table_schema', 'public')->where('table_name', 'messages')->where('column_name', $column)
            ->first();

        return $row === null ? 'MISSING' : (string) $row->is_nullable;
    }

    private static function indexDefinition(string $name): string
    {
        return (string) (DB::table('pg_indexes')->where('schemaname', 'public')->where('indexname', $name)->value('indexdef') ?? '');
    }

    private static function foreignKeyCount(string $table): int
    {
        return DB::table('information_schema.table_constraints')
            ->where('constraint_type', 'FOREIGN KEY')->where('table_schema', 'public')->where('table_name', $table)
            ->count();
    }

    private static function checkConstraintCount(string $table, string $name): int
    {
        return DB::table('information_schema.table_constraints')
            ->where('constraint_type', 'CHECK')->where('constraint_schema', 'public')
            ->where('table_name', $table)->where('constraint_name', $name)
            ->count();
    }

    private static function phinxVersion(): int
    {
        return (int) DB::table('phinxlog')->orderByDesc('version')->value('version');
    }
}
