<?php

declare(strict_types=1);

namespace tests\Feature\Can;

use app\support\UuidV7;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use tests\Support\IdentityTestApp;

/**
 * Can 三张表在真实 PostgreSQL 上的行为：列类型、索引（含 DESC 排序）、CHECK 约束、
 * 同模块外键与跨模块零外键，以及回滚 / 重放。板块集合是部署配置数据：
 * 迁移不播种正式海，测试用隔离 fixture 自建。
 */
final class CanMigrationTest extends CanTestCase
{
    protected function setUp(): void
    {
        // 上一条用例可能把库留在旧版本，先整体重置
        IdentityTestApp::boot();
        self::resetSchema();
        parent::setUp();
    }

    public function testFreshDatabaseMigratesToCanSchemaWithoutSeedData(): void
    {
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());
        // 迁移只建表不播种：板块集合由部署配置写入
        $this->assertSame(0, (int) DB::table('seas')->count());

        $this->assertSame(1, self::checkConstraintCount('seas', 'ck_seas_positive_id'));
        $this->assertSame(1, self::indexCount('uk_seas_slug'));

        // cans：同模块 sea 外键存在，author_user_id 是跨模块逻辑标识（零外键）；无 media_items
        $this->assertSame(1, self::foreignKeyCount('cans'));
        $this->assertSame('NO', self::nullable('cans', 'author_user_id'));
        $this->assertSame(0, self::columnCount('cans', 'media_items'));
        $this->assertSame('YES', self::nullable('cans', 'updated_at'));
        $this->assertSame(1, self::checkConstraintCount('cans', 'ck_cans_visibility'));
        $this->assertSame(1, self::checkConstraintCount('cans', 'ck_cans_counts_non_negative'));
        $indexes = self::indexes('cans');
        $this->assertStringEndsWith('USING btree (sea_id, created_at DESC, id DESC)', $indexes['idx_cans_sea_created'] ?? '');

        // can_participants：复合主键、唯一 scoped_token、身份互斥 CHECK、同模块 cans 外键；无 is_op
        $this->assertSame(1, self::foreignKeyCount('can_participants'));
        $this->assertSame(1, self::checkConstraintCount('can_participants', 'ck_can_participants_identity'));
        $this->assertSame(1, self::indexCount('uk_can_participants_scoped_token'));
        $this->assertSame(0, self::columnCount('can_participants', 'is_op'));
    }

    public function testCansRejectBadVisibilityNegativeCountsAndForeignSea(): void
    {
        $userId = $this->makeCanUser()['id'];
        $this->makeSea(1);
        $insert = static fn (array $overrides): bool => DB::table('cans')->insert(array_merge([
            'id' => UuidV7::generate(),
            'sea_id' => 1,
            'author_user_id' => $userId,
            'content' => 'x',
            'created_at' => '2026-12-01 00:00:00+00',
        ], $overrides));

        // 非法可见性、负计数、不存在的海（同模块外键）都被数据库约束拒绝
        foreach ([
            'bad visibility' => ['visibility' => 'GONE'],
            'negative reply_count' => ['reply_count' => -1],
            'negative like_count' => ['like_count' => -1],
            'foreign sea' => ['sea_id' => 999],
        ] as $label => $overrides) {
            try {
                $insert($overrides);
                $this->fail("约束缺失，$label 竟然写入成功");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testParticipantIdentityCheckIsEnforced(): void
    {
        $userId = $this->makeCanUser()['id'];
        $this->makeSea(1);
        $canId = UuidV7::generate();
        DB::table('cans')->insert(['id' => $canId, 'sea_id' => 1, 'author_user_id' => $userId, 'content' => 'x', 'created_at' => '2026-12-01 00:00:00+00']);

        // REAL 必须没有 persona_id
        try {
            DB::table('can_participants')->insert(['can_id' => $canId, 'user_id' => $userId, 'scoped_token' => '0123456789abcdef', 'identity_mode' => 'REAL', 'persona_id' => UuidV7::generate()]);
            $this->fail('约束缺失，REAL 带 persona_id 竟然写入成功');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // 合法 REAL 可写入；PERSONA 必须带 persona_id
        DB::table('can_participants')->insert(['can_id' => $canId, 'user_id' => $userId, 'scoped_token' => '0123456789abcdef', 'identity_mode' => 'REAL', 'persona_id' => null]);
        try {
            DB::table('can_participants')->insert(['can_id' => $canId, 'user_id' => UuidV7::generate(), 'scoped_token' => 'fedcba9876543210', 'identity_mode' => 'PERSONA', 'persona_id' => null]);
            $this->fail('约束缺失，PERSONA 缺 persona_id 竟然写入成功');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
        DB::table('can_participants')->insert(['can_id' => $canId, 'user_id' => UuidV7::generate(), 'scoped_token' => 'fedcba9876543210', 'identity_mode' => 'PERSONA', 'persona_id' => UuidV7::generate()]);
        $this->assertSame(2, (int) DB::table('can_participants')->count());
    }

    public function testCanTablesRollBackAndReplay(): void
    {
        self::rollbackTo(20261203030000);
        $this->assertSame(0, self::columnCount('seas', 'slug'));
        $this->assertSame(0, self::columnCount('cans', 'visibility'));
        $this->assertSame(0, self::columnCount('can_participants', 'scoped_token'));
        foreach (['idx_cans_sea_created', 'uk_can_participants_scoped_token', 'uk_seas_slug'] as $index) {
            $this->assertSame(0, self::indexCount($index));
        }

        self::migrate();
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());
        $this->assertSame(0, (int) DB::table('seas')->count(), '回放后仍不播种正式板块');
    }

    private static function nullable(string $table, string $column): string
    {
        $row = DB::table('information_schema.columns')
            ->where('table_schema', 'public')->where('table_name', $table)->where('column_name', $column)
            ->first();

        return $row === null ? 'MISSING' : (string) $row->is_nullable;
    }

    private static function foreignKeyCount(string $table): int
    {
        return (int) DB::table('information_schema.table_constraints')
            ->where('constraint_type', 'FOREIGN KEY')->where('table_schema', 'public')->where('table_name', $table)
            ->count();
    }

    private static function checkConstraintCount(string $table, string $name): int
    {
        return (int) DB::table('information_schema.table_constraints')
            ->where('constraint_type', 'CHECK')->where('constraint_schema', 'public')
            ->where('table_name', $table)->where('constraint_name', $name)
            ->count();
    }

    /** @return array<string, string> */
    private static function indexes(string $table): array
    {
        return DB::table('pg_indexes')->where('schemaname', 'public')->where('tablename', $table)
            ->pluck('indexdef', 'indexname')->all();
    }

    private static function phinxVersion(): int
    {
        return (int) DB::table('phinxlog')->orderByDesc('version')->value('version');
    }
}
