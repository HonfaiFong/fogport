<?php

declare(strict_types=1);

namespace tests\Feature\Chat;

use app\support\UuidV7;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use tests\Support\IdentityTestApp;

/**
 * Chat 三张表在真实 PostgreSQL 上的行为：列类型、唯一约束（pair_key / seq / client_msg_id）、
 * CHECK 约束（含 REAL 即亮相、客户端消息必带幂等键、body 必为 JSON 对象）、
 * 同模块外键（消息发送者属于该会话；复合外键已间接约束会话，无重复直接外键）
 * 与跨模块零外键，以及回滚 / 重放。
 */
final class ChatMigrationTest extends ChatTestCase
{
    protected function setUp(): void
    {
        // 上一条用例可能把库留在旧版本，先整体重置
        IdentityTestApp::boot();
        self::resetSchema();
        parent::setUp();
    }

    public function testFreshDatabaseMigratesToChatSchema(): void
    {
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());

        // conversations：pair_key 唯一、last_seq 从 0 开始、来源是跨模块逻辑标识（零外键）；
        // status 镜像列已随 20261207010000 删除（授权直查 Safety 真值，无本地派生状态）
        $this->assertSame(1, self::indexCount('uk_conversations_pair_key'));
        $this->assertSame(1, self::checkConstraintCount('conversations', 'ck_conversations_source_type'));
        $this->assertSame(0, self::checkConstraintCount('conversations', 'ck_conversations_status'));
        $this->assertSame('MISSING', self::conversationColumnNullable('status'), 'status 列应已删除');
        $this->assertSame(1, self::checkConstraintCount('conversations', 'ck_conversations_last_seq_non_negative'));
        $this->assertSame('NO', self::conversationColumnNullable('last_seq'));
        $this->assertSame('0', (string) self::lastSeqDefault());
        $this->assertSame(0, self::foreignKeyCount('conversations'));
        $this->assertSame('YES', self::conversationColumnNullable('last_msg_preview'));
        $this->assertSame('NO', self::conversationColumnNullable('last_msg_at'));

        // conversation_members：复合主键、REAL/PERSONA 互斥与 REAL 即亮相 CHECK、(user_id, conversation_id) 索引
        $this->assertSame(1, self::foreignKeyCount('conversation_members'));
        $this->assertSame(1, self::checkConstraintCount('conversation_members', 'ck_conversation_members_initial_mode'));
        $this->assertSame(1, self::checkConstraintCount('conversation_members', 'ck_conversation_members_persona'));
        $this->assertSame(1, self::checkConstraintCount('conversation_members', 'ck_conversation_members_real_revealed'));
        $this->assertSame(1, self::checkConstraintCount('conversation_members', 'ck_conversation_members_last_read_non_negative'));
        $this->assertSame(1, self::indexCount('idx_conversation_members_user_conversation'));
        $this->assertStringEndsWith('(user_id, conversation_id)', self::memberLookupIndexDefinition());
        $this->assertSame(['conversation_id', 'user_id'], array_values(self::membershipPrimaryKey()));

        // messages：发送者成员复合外键是唯一外键（间接约束会话，无重复直接外键）
        // + 两条唯一约束 + 类型 / 序号 / 幂等键 / JSON 对象 CHECK
        $this->assertSame(1, self::foreignKeyCount('messages'));
        $this->assertSame(1, self::indexCount('uk_messages_conversation_seq'));
        $this->assertSame(1, self::indexCount('uk_messages_client_msg_id'));
        $this->assertSame(1, self::checkConstraintCount('messages', 'ck_messages_msg_type'));
        $this->assertSame(1, self::checkConstraintCount('messages', 'ck_messages_seq_positive'));
        $this->assertSame(1, self::checkConstraintCount('messages', 'ck_messages_client_msg_required'));
        $this->assertSame(1, self::checkConstraintCount('messages', 'ck_messages_body_object'));
        $this->assertSame('jsonb', self::messageBodyType());
    }

    public function testChatTablesRejectBadEnumsDuplicateSeqAndForeignSender(): void
    {
        [$userA, $userB] = [$this->makeCanUser()['id'], $this->makeCanUser()['id']];
        $conversationId = UuidV7::generate();
        $firstPairKey = "CAN:" . UuidV7::generate() . ":$userA|$userB";
        $insertConversation = static fn (array $overrides): bool => DB::table('conversations')->insert(array_merge([
            'id' => $conversationId,
            'source_type' => 'CAN',
            'source_id' => UuidV7::generate(),
            'pair_key' => $firstPairKey,
            'last_msg_at' => '2026-12-01 00:00:00+00',
            'created_at' => '2026-12-01 00:00:00+00',
        ], $overrides));
        $this->assertTrue($insertConversation([]));
        foreach (['COMMENT', 'FLASH_MATCH', 'PROFILE'] as $sourceType) {
            $this->assertTrue($insertConversation([
                'id' => UuidV7::generate(),
                'source_type' => $sourceType,
                'pair_key' => "$sourceType:" . UuidV7::generate() . ":$userA|$userB",
            ]), "合法来源 $sourceType 必须可写入");
        }

        // 非法来源 / 负 last_seq / 重复 pair_key 都被约束拒绝（status 列已不存在，写入即报未知列）
        foreach ([
            'bad source_type' => ['source_type' => 'USER'],
            'negative last_seq' => ['last_seq' => -1],
            'duplicate pair_key' => ['pair_key' => $firstPairKey],
        ] as $label => $overrides) {
            try {
                $insertConversation($overrides + ['id' => UuidV7::generate()]);
                $this->fail("约束缺失，「{$label}」竟然写入成功");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        // 成员：REAL 必无 persona 且必须已亮相；PERSONA 必填分身；非法模式被 CHECK 拒绝
        $insertMember = static fn (array $overrides): bool => DB::table('conversation_members')->insert(array_merge([
            'conversation_id' => $conversationId,
            'user_id' => $userA,
            'initial_mode' => 'REAL',
            'identity_revealed' => true,
            'revealed_at' => '2026-12-01 00:00:00+00',
        ], $overrides));
        $this->assertTrue($insertMember([]));
        foreach ([
            'REAL with persona' => ['persona_id' => UuidV7::generate()],
            'REAL unrevealed' => ['identity_revealed' => false, 'revealed_at' => null],
            'bad mode' => ['initial_mode' => 'ANON'],
        ] as $label => $overrides) {
            try {
                $insertMember($overrides + ['user_id' => UuidV7::generate()]);
                $this->fail("约束缺失，「{$label}」竟然写入成功");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertTrue($insertMember(['user_id' => $userB, 'initial_mode' => 'PERSONA', 'persona_id' => UuidV7::generate(), 'identity_revealed' => false, 'revealed_at' => null]));

        // 消息：发送者必须是该会话成员（同模块复合外键）；seq 唯一且非负；客户端消息必带幂等键；body 必为对象
        $insertMessage = static fn (array $overrides): bool => DB::table('messages')->insert(array_merge([
            'id' => UuidV7::generate(),
            'conversation_id' => $conversationId,
            'seq' => 1,
            'sender_user_id' => $userA,
            'msg_type' => 'TEXT',
            'body' => '{"text":"hi"}',
            'client_msg_id' => 'msg-1',
            'created_at' => '2026-12-01 00:00:00+00',
        ], $overrides));
        $this->assertTrue($insertMessage([]));
        foreach ([
            // 独立 seq / 幂等键：确保命中的是发送者成员外键而非唯一约束
            'sender not member' => ['sender_user_id' => UuidV7::generate(), 'seq' => 99, 'client_msg_id' => 'fk-probe'],
            'duplicate seq' => [],
            'zero seq' => ['seq' => 0],
            'bad msg_type' => ['msg_type' => 'FILE'],
            'TEXT without client_msg_id' => ['client_msg_id' => null],
            'body not object' => ['body' => '["text"]'],
        ] as $label => $overrides) {
            try {
                $insertMessage($overrides);
                $this->fail("约束缺失，「{$label}」竟然写入成功");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
        // 同发送者同 client_msg_id 重复写入被唯一约束拒绝；SYSTEM_REVEAL 免幂等键、空对象 body 可多条
        try {
            $insertMessage(['id' => UuidV7::generate(), 'seq' => 2]);
            $this->fail('约束缺失，重复 client_msg_id 竟然写入成功');
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);
        }
        $this->assertTrue($insertMessage(['id' => UuidV7::generate(), 'seq' => 3, 'client_msg_id' => null, 'msg_type' => 'SYSTEM_REVEAL', 'body' => '{}']));
        $this->assertTrue($insertMessage(['id' => UuidV7::generate(), 'seq' => 4, 'client_msg_id' => null, 'msg_type' => 'SYSTEM_REVEAL', 'body' => '{}']));
    }

    public function testChatTablesRollBackAndReplay(): void
    {
        self::rollbackTo(20261205020000);
        foreach (['conversations', 'conversation_members', 'messages'] as $table) {
            $this->assertSame(0, self::columnCount($table, 'id'), "$table 应随回滚删除");
        }
        foreach (['uk_conversations_pair_key', 'uk_messages_conversation_seq', 'uk_messages_client_msg_id', 'idx_conversation_members_user_conversation'] as $index) {
            $this->assertSame(0, self::indexCount($index));
        }

        self::migrate();
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());
    }

    /** 回退顺序契约：旧版本回退前先 rollback 恢复 status 列，再回到头部重新删除 */
    public function testStatusColumnDropRestoresOnRollbackAndDropsAgainOnReplay(): void
    {
        // 回退到建表迁移：down() 以 DEFAULT 'ACTIVE' 补回列与 CHECK（不回填 CLOSED_BY_BLOCK，
        // 旧代码授权同样直查真值，回退期间无行为差异）
        self::rollbackTo(20261206010000);
        $this->assertSame('NO', self::conversationColumnNullable('status'));
        $this->assertSame(1, self::checkConstraintCount('conversations', 'ck_conversations_status'));
        $this->assertSame("'ACTIVE'::character varying", (string) self::columnDefault('conversations', 'status'));

        // 重新推进到头部：列再次删除
        self::migrate();
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());
        $this->assertSame('MISSING', self::conversationColumnNullable('status'));
    }

    private static function conversationColumnNullable(string $column): string
    {
        $row = DB::table('information_schema.columns')
            ->where('table_schema', 'public')->where('table_name', 'conversations')->where('column_name', $column)
            ->first();

        return $row === null ? 'MISSING' : (string) $row->is_nullable;
    }

    private static function lastSeqDefault(): ?string
    {
        return self::columnDefault('conversations', 'last_seq');
    }

    private static function columnDefault(string $table, string $column): ?string
    {
        $row = DB::table('information_schema.columns')
            ->where('table_schema', 'public')->where('table_name', $table)->where('column_name', $column)
            ->first();

        return $row?->column_default;
    }

    private static function messageBodyType(): string
    {
        $row = DB::table('information_schema.columns')
            ->where('table_schema', 'public')->where('table_name', 'messages')->where('column_name', 'body')
            ->first();

        return (string) ($row->data_type ?? 'MISSING');
    }

    private static function memberLookupIndexDefinition(): string
    {
        return (string) (DB::table('pg_indexes')->where('schemaname', 'public')->where('indexname', 'idx_conversation_members_user_conversation')->value('indexdef') ?? '');
    }

    /** @return list<string> */
    private static function membershipPrimaryKey(): array
    {
        $constraintNames = DB::table('information_schema.table_constraints')
            ->where('constraint_type', 'PRIMARY KEY')
            ->where('table_schema', 'public')
            ->where('table_name', 'conversation_members')
            ->pluck('constraint_name');

        return DB::table('information_schema.key_column_usage')
            ->whereIn('constraint_name', $constraintNames)
            ->where('table_schema', 'public')
            ->where('table_name', 'conversation_members')
            ->orderBy('ordinal_position')
            ->pluck('column_name')
            ->all();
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
