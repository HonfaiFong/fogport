<?php

declare(strict_types=1);

namespace tests\Feature\Safety;

use app\support\UuidV7;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use tests\Support\IdentityTestApp;

/**
 * Safety 三张表在真实 PostgreSQL 上的行为：列类型、索引（含部分索引与 DESC 排序）、
 * CHECK 约束、跨模块零外键，以及回滚 / 重放。
 */
final class SafetyMigrationTest extends SafetyTestCase
{
    protected function setUp(): void
    {
        // 上一条用例可能把库留在旧版本，先整体重置
        IdentityTestApp::boot();
        self::resetSchema();
        parent::setUp();
    }

    public function testFreshDatabaseMigratesToSafetySchema(): void
    {
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());

        // user_blocks：复合主键 + 唯一 id + CHECK 禁自拉黑，无跨模块外键
        $this->assertSame('NO', self::nullable('user_blocks', 'id'));
        $this->assertSame('NO', self::nullable('user_blocks', 'source_context'));
        $this->assertSame(0, self::foreignKeyCount('user_blocks'));
        $this->assertSame(1, self::checkConstraintCount('user_blocks', 'ck_user_blocks_not_self'));

        // reports
        $this->assertSame('NO', self::nullable('reports', 'target_user_id'));
        $this->assertSame('YES', self::nullable('reports', 'updated_at'));
        $this->assertSame(0, self::foreignKeyCount('reports'));

        // banned_fingerprints
        $this->assertSame('NO', self::nullable('banned_fingerprints', 'value_hash'));
        $this->assertSame('YES', self::nullable('banned_fingerprints', 'lifted_at'));
        $this->assertSame(0, self::foreignKeyCount('banned_fingerprints'));
    }

    public function testUserBlocksIndexesAreCreatedAndRolledBack(): void
    {
        $indexes = self::indexes('user_blocks');
        $this->assertStringContainsString('UNIQUE INDEX', $indexes['uk_user_blocks_id']);
        $this->assertStringContainsString('(id)', $indexes['uk_user_blocks_id']);
        // PostgreSQL 的复合主键在 pg_indexes 里呈现为唯一索引
        $this->assertStringContainsString('UNIQUE INDEX', $indexes['user_blocks_pkey']);
        $this->assertStringContainsString('(blocker_user_id, blocked_user_id)', $indexes['user_blocks_pkey']);
        $this->assertStringEndsWith('USING btree (blocked_user_id, blocker_user_id)', $indexes['idx_user_blocks_blocked_blocker']);
        $this->assertStringEndsWith('USING btree (blocker_user_id, created_at DESC, id DESC)', $indexes['idx_user_blocks_blocker_created']);

        self::rollbackTo(20261202020000);
        $this->assertSame(0, self::columnCount('user_blocks', 'id'));
        foreach (array_keys($indexes) as $index) {
            $this->assertSame(0, self::indexCount($index));
        }
        self::migrate();
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());
    }

    public function testReportsIndexesAreCreatedAndRolledBack(): void
    {
        $indexes = self::indexes('reports');
        $this->assertStringContainsString('UNIQUE INDEX', $indexes['uk_reports_reporter_target']);
        $this->assertStringContainsString('(reporter_id, target_type, target_id)', $indexes['uk_reports_reporter_target']);
        $this->assertStringEndsWith('USING btree (target_type, target_id, status)', $indexes['idx_reports_target_status']);
        $this->assertStringEndsWith('USING btree (target_user_id, created_at DESC)', $indexes['idx_reports_target_user_created']);
        $this->assertStringEndsWith('USING btree (status, created_at DESC)', $indexes['idx_reports_status_created']);

        self::rollbackTo(20261203010000);
        $this->assertSame(0, self::columnCount('reports', 'id'));
        foreach (array_keys($indexes) as $index) {
            $this->assertSame(0, self::indexCount($index));
        }
        self::migrate();
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());
    }

    public function testBannedFingerprintsHasPartialIndexesAndRollsBack(): void
    {
        $indexes = self::indexes('banned_fingerprints');
        $this->assertStringContainsString('UNIQUE INDEX', $indexes['uk_banned_fingerprints_active']);
        $this->assertStringContainsString('(type, value_hash) WHERE (lifted_at IS NULL)', $indexes['uk_banned_fingerprints_active']);
        $this->assertStringContainsString('(expires_at) WHERE ((lifted_at IS NULL) AND (expires_at IS NOT NULL))', $indexes['idx_banned_fingerprints_expires']);
        $this->assertStringContainsString('(source_user_id)', $indexes['idx_banned_fingerprints_source_user']);

        self::rollbackTo(20261203020000);
        $this->assertSame(0, self::columnCount('banned_fingerprints', 'id'));
        foreach (array_keys($indexes) as $index) {
            $this->assertSame(0, self::indexCount($index));
        }
        self::migrate();
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());
    }

    public function testCompositePrimaryKeyRejectsDuplicateRelations(): void
    {
        $a = $this->makeUser()['user']['id'];
        $b = $this->makeUser()['user']['id'];
        $this->blocks->blockUsersInternal($a, $b, 'CAN', '测试载体');

        // 复合主键物理兜底：service 层的 ON CONFLICT 已被业务用例覆盖，这里直接打重复行，
        // 必须命中的是 user_blocks_pkey（SQLSTATE 23505）而不是 UUID 语法错误（22P02）
        try {
            DB::table('user_blocks')->insert([
                'id' => UuidV7::generate(),
                'blocker_user_id' => $a,
                'blocked_user_id' => $b,
                'source_context' => '{}',
                'created_at' => '2026-12-02 00:00:00+00',
            ]);
            $this->fail('复合主键必须拒绝重复关系');
        } catch (UniqueConstraintViolationException $e) {
            $this->assertStringContainsString('23505', $e->getMessage());
            $this->assertStringContainsString('user_blocks_pkey', $e->getMessage());
        }
    }

    public function testSelfBlockIsRejectedByCheckConstraint(): void
    {
        $a = $this->makeUser()['user']['id'];

        // CHECK 物理兜底：必须命中的是 ck_user_blocks_not_self（SQLSTATE 23514）而不是 UUID 语法错误
        try {
            DB::table('user_blocks')->insert([
                'id' => UuidV7::generate(),
                'blocker_user_id' => $a,
                'blocked_user_id' => $a,
                'source_context' => '{}',
                'created_at' => '2026-12-02 00:00:00+00',
            ]);
            $this->fail('CHECK 约束必须拒绝自拉黑');
        } catch (QueryException $e) {
            $this->assertStringContainsString('23514', $e->getMessage());
            $this->assertStringContainsString('ck_user_blocks_not_self', $e->getMessage());
        }
    }

    private static function nullable(string $table, string $column): string
    {
        return (string) DB::table('information_schema.columns')
            ->where('table_schema', 'public')->where('table_name', $table)->where('column_name', $column)
            ->value('is_nullable');
    }

    private static function foreignKeyCount(string $table): int
    {
        return DB::table('information_schema.table_constraints')->where('table_schema', 'public')
            ->where('table_name', $table)->where('constraint_type', 'FOREIGN KEY')->count();
    }

    private static function checkConstraintCount(string $table, string $name): int
    {
        /** @noinspection SqlNoDataSourceInspection PostgreSQL 由 docker compose 提供，IDE 侧不配置数据源。 */
        return (int) DB::scalar("SELECT COUNT(*) FROM pg_constraint WHERE conrelid = ?::regclass AND conname = ? AND contype = 'c'", ["public.$table", $name]);
    }

    /** @return array<string, string> indexname => indexdef */
    private static function indexes(string $table): array
    {
        return DB::table('pg_indexes')->where('schemaname', 'public')->where('tablename', $table)
            ->pluck('indexdef', 'indexname')->all();
    }

    private static function phinxVersion(): int
    {
        return (int) DB::table('phinxlog')->max('version');
    }
}
