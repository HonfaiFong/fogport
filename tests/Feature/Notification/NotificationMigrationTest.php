<?php

declare(strict_types=1);

namespace tests\Feature\Notification;

use app\Modules\Notification\Model\Notification;
use app\support\UuidV7;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use tests\Support\IdentityTestApp;

/**
 * Notification 迁移在真实 PostgreSQL 上的契约：
 * 列类型、CHECK 约束（type / dedupe_key 非空 / payload 对象）、唯一约束 (user_id, dedupe_key)、
 * 列表索引与未读部分索引、零外键、可完整回滚重放，以及真实 EXPLAIN 索引命中校验。
 */
final class NotificationMigrationTest extends NotificationTestCase
{
    protected function setUp(): void
    {
        IdentityTestApp::boot();
        self::resetSchema();
        parent::setUp();
    }

    public function testFreshDatabaseMigratesToNotificationsSchema(): void
    {
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());

        $this->assertSame(0, self::foreignKeyCount('notifications'), '跨模块零外键');
        $this->assertSame(1, self::indexCount('uk_notifications_user_dedupe'));
        $this->assertSame(1, self::indexCount('idx_notifications_user_created'));
        $this->assertSame(1, self::indexCount('idx_notifications_user_unread_type'));

        $this->assertSame(1, self::checkConstraintCount('notifications', 'ck_notifications_type'));
        $this->assertSame(1, self::checkConstraintCount('notifications', 'ck_notifications_dedupe_key_non_empty'));
        $this->assertSame(1, self::checkConstraintCount('notifications', 'ck_notifications_payload_object'));

        $this->assertSame('jsonb', self::columnType('notifications', 'payload'));
        $this->assertSame('boolean', self::columnType('notifications', 'is_read'));
        $this->assertSame('timestamp with time zone', self::columnType('notifications', 'created_at'));

        $createdIdx = self::indexDefinition('idx_notifications_user_created');
        $this->assertStringContainsString('(user_id, created_at DESC, id DESC)', $createdIdx);

        $unreadIdx = self::indexDefinition('idx_notifications_user_unread_type');
        $this->assertStringContainsString('(user_id, type)', $unreadIdx);
        $this->assertStringContainsString('WHERE (is_read = false)', $unreadIdx);
    }

    public function testNotificationsConstraintsRejectInvalidRowsAndDuplicates(): void
    {
        $userId = UuidV7::generate();
        $canId = UuidV7::generate();
        $commentId = UuidV7::generate();
        $dedupeKey = "comment:$commentId";

        $insert = static fn (array $overrides): bool => DB::table('notifications')->insert(array_merge([
            'id' => UuidV7::generate(),
            'user_id' => $userId,
            'type' => Notification::TYPE_CAN_COMMENTED,
            'dedupe_key' => $dedupeKey,
            'payload' => json_encode(['can_id' => $canId, 'comment_id' => $commentId], JSON_THROW_ON_ERROR),
            'is_read' => false,
            'created_at' => '2026-12-14 08:00:00.123456+00',
        ], $overrides));

        $this->assertTrue($insert([]));
        foreach ([Notification::TYPE_COMMENT_REPLIED, Notification::TYPE_CAN_LIKED] as $type) {
            $this->assertTrue($insert([
                'type' => $type,
                'dedupe_key' => 'dedupe-' . UuidV7::generate(),
            ]));
        }

        // 唯一约束 (user_id, dedupe_key) 拒绝重复写入
        try {
            $insert([]);
            $this->fail('唯一约束缺失，重复 (user_id, dedupe_key) 竟然写入成功');
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);
        }

        // CHECK 约束拒绝非法类型（含出站占位 UNAVAILABLE）、空 dedupe_key、非对象 payload
        foreach ([
            'unavailable type' => ['type' => Notification::TYPE_UNAVAILABLE, 'dedupe_key' => 'k1'],
            'unknown type' => ['type' => 'SYSTEM_NOTICE', 'dedupe_key' => 'k2'],
            'empty dedupe_key' => ['dedupe_key' => ''],
            'array payload' => ['payload' => '["can_id"]', 'dedupe_key' => 'k3'],
            'scalar payload' => ['payload' => '"str"', 'dedupe_key' => 'k4'],
        ] as $label => $overrides) {
            try {
                $insert($overrides);
                $this->fail("约束缺失，「{$label}」竟然写入成功");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testNotificationsMigrationRollsBackAndReplaysCleanly(): void
    {
        self::rollbackTo(20261208010000);
        $this->assertSame(0, self::columnCount('notifications', 'id'));
        foreach (['uk_notifications_user_dedupe', 'idx_notifications_user_created', 'idx_notifications_user_unread_type'] as $index) {
            $this->assertSame(0, self::indexCount($index));
        }

        self::migrate();
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());
        $this->assertSame(1, self::columnCount('notifications', 'id'));
        $this->assertSame(1, self::indexCount('uk_notifications_user_dedupe'));
        $this->assertSame(1, self::indexCount('idx_notifications_user_created'));
        $this->assertSame(1, self::indexCount('idx_notifications_user_unread_type'));
    }

    public function testQueryPlansUseExpectedIndexes(): void
    {
        // 写入足够多行（跨多用户，低选择度）并 ANALYZE，避免极小表全扫误判，核实两条核心查询均命中对应索引
        $targetUser = UuidV7::generate();
        $otherUsers = array_map(static fn (): string => UuidV7::generate(), range(1, 49));
        $rows = [];
        for ($i = 0; $i < 2000; $i++) {
            $owner = $i % 100 === 0 ? $targetUser : $otherUsers[$i % count($otherUsers)];
            $rows[] = [
                'id' => UuidV7::generate(),
                'user_id' => $owner,
                'type' => match ($i % 3) {
                    0 => Notification::TYPE_CAN_COMMENTED,
                    1 => Notification::TYPE_COMMENT_REPLIED,
                    default => Notification::TYPE_CAN_LIKED,
                },
                'dedupe_key' => "seed-$i",
                'payload' => '{}',
                'is_read' => ($i % 4) !== 0,
                'created_at' => sprintf('2026-12-14 %02d:%02d:%02d+00', 8 + intdiv($i, 3600), intdiv($i % 3600, 60), $i % 60),
            ];
            if (count($rows) === 500) {
                DB::table('notifications')->insert($rows);
                $rows = [];
            }
        }
        if ($rows !== []) {
            DB::table('notifications')->insert($rows);
        }
        DB::statement('ANALYZE notifications');

        $listPlan = implode("\n", array_map(
            static fn (object $r): string => (string) $r->{'QUERY PLAN'},
            DB::select(
                'EXPLAIN SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 21',
                [$targetUser],
            ),
        ));
        $this->assertStringContainsString('idx_notifications_user_created', $listPlan, $listPlan);

        $unreadPlan = implode("\n", array_map(
            static fn (object $r): string => (string) $r->{'QUERY PLAN'},
            DB::select(
                'EXPLAIN SELECT type, COUNT(*) AS cnt FROM notifications WHERE user_id = ? AND is_read = false GROUP BY type',
                [$targetUser],
            ),
        ));
        $this->assertStringContainsString('idx_notifications_user_unread_type', $unreadPlan, $unreadPlan);
    }

    private static function columnType(string $table, string $column): string
    {
        $row = DB::table('information_schema.columns')
            ->where('table_schema', 'public')->where('table_name', $table)->where('column_name', $column)
            ->first();

        return (string) ($row->data_type ?? 'MISSING');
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
