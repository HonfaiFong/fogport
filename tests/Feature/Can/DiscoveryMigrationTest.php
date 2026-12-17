<?php

declare(strict_types=1);

namespace tests\Feature\Can;

use app\Modules\Can\Model\Can;
use app\Modules\Can\Model\Comment;
use app\support\UuidV7;
use Illuminate\Support\Facades\DB;
use tests\Support\IdentityTestApp;

/**
 * M8 发现流部分索引迁移在真实 PostgreSQL 16 上的契约：
 * - 新建部分索引 idx_cans_discovery_public 的精确定义（created_at DESC, id DESC WHERE visibility='PUBLIC'）；
 * - 从 M7（20261210010000）升级、回滚至 M7、重放及全新建库，不触碰既有索引；
 * - 在多海、不同公开占比、拉黑作者与同微秒数据上执行参数化 EXPLAIN (ANALYZE, BUFFERS)，
 *   核实发现流首屏 / 深页与评论定位双向翻页均按索引序扫描、无额外 Sort。
 */
final class DiscoveryMigrationTest extends CanTestCase
{
    private const int M7_VERSION = 20261210010000;

    protected function setUp(): void
    {
        IdentityTestApp::boot();
        self::resetSchema();
        parent::setUp();
    }

    public function testFreshDatabaseCreatesDiscoveryIndexWithExactDefinition(): void
    {
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());

        $definition = self::indexDefinition('idx_cans_discovery_public');
        $this->assertStringContainsString('ON public.cans USING btree (created_at DESC, id DESC)', $definition);
        $this->assertStringContainsString("WHERE ((visibility)::text = 'PUBLIC'::text)", $definition);

        // 迁移不新增业务表与 Redis 键；既有索引不受影响
        foreach (['idx_cans_sea_created', 'idx_cans_author_created', 'idx_comments_can_created'] as $existing) {
            $this->assertSame(1, self::indexCount($existing), "既有索引 $existing 应保持不变");
        }
    }

    public function testMigrationUpgradesFromM7RollsBackCleanlyAndReplays(): void
    {
        // 回滚到 M7：本次索引消失，M7 及之前的既有索引保持完整
        self::rollbackTo(self::M7_VERSION);
        $this->assertSame(self::M7_VERSION, self::phinxVersion());
        $this->assertSame(0, self::indexCount('idx_cans_discovery_public'), '回滚到 M7 后部分索引应被删除');
        foreach (['idx_cans_sea_created', 'idx_cans_author_created', 'idx_comments_can_created'] as $existing) {
            $this->assertSame(1, self::indexCount($existing), "既有索引 $existing 不应受 M8 回滚影响");
        }

        // 从 M7 重放升级至 M8 头版本
        self::migrate();
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());
        $this->assertSame(1, self::indexCount('idx_cans_discovery_public'), '重放后部分索引应存在');
    }

    public function testDiscoveryAndCommentContextPlansUseOrderedIndexScans(): void
    {
        // 构造代表性数据：三海（海 1、2 为白名单海，海 3 排除）、高公开占比、拉黑作者、同微秒
        $this->makeSea(1);
        $this->makeSea(2);
        $this->makeSea(3);

        $viewer = UuidV7::generate();
        $blockedAuthor = UuidV7::generate();
        $authors = array_map(static fn (): string => UuidV7::generate(), range(1, 48));
        $sameTs = '2026-12-14 08:30:00.123456+00';

        $canRows = [];
        $participantRows = [];
        for ($i = 0; $i < 6000; $i++) {
            $canId = UuidV7::generate();
            $author = $i % 12 === 0 ? $blockedAuthor : $authors[$i % count($authors)];
            $visibility = match ($i % 10) {
                0 => Can::VISIBILITY_DELETED,
                1 => Can::VISIBILITY_PRIVATE,
                2 => Can::VISIBILITY_SHADOW_HIDDEN,
                default => Can::VISIBILITY_PUBLIC,
            };
            $ts = ($i >= 80 && $i < 95) ? $sameTs : sprintf(
                '2026-12-14 %02d:%02d:%02d.%06d+00',
                intdiv($i, 3600) % 24,
                intdiv($i % 3600, 60),
                $i % 60,
                ($i * 137) % 1000000,
            );
            $canRows[] = [
                'id' => $canId,
                'sea_id' => ($i % 3) + 1,
                'author_user_id' => $author,
                'content' => "样本罐头 #$i",
                'visibility' => $visibility,
                'allow_comment' => $i % 7 !== 0,
                'show_guardian' => false,
                'reply_count' => $i % 3 === 0 ? 0 : $i % 5,
                'like_count' => 0,
                'created_at' => $ts,
                'updated_at' => $ts,
            ];
            $participantRows[] = [
                'can_id' => $canId,
                'user_id' => $author,
                'scoped_token' => substr(hash('sha256', "$canId:$author"), 0, 16),
                'identity_mode' => 'REAL',
            ];
            if (count($canRows) === 500) {
                DB::table('cans')->insert($canRows);
                DB::table('can_participants')->insertOrIgnore($participantRows);
                $canRows = [];
                $participantRows = [];
            }
        }
        DB::statement('ANALYZE cans');

        $blocked = [$blockedAuthor, $viewer];

        // 发现流 latest 首屏：两海聚合按序扫描命中 LIMIT 即止，无额外 Sort
        $latestFirst = self::explainPlan(
            'SELECT * FROM cans WHERE sea_id = ANY (?::smallint[]) AND visibility = ? AND author_user_id <> ? AND author_user_id <> ALL (?::uuid[]) '
            . 'ORDER BY created_at DESC, id DESC LIMIT 21',
            ['{1,2}', Can::VISIBILITY_PUBLIC, $viewer, self::uuidArrayLiteral($blocked)],
        );
        $this->assertStringContainsString('idx_cans_discovery_public', $latestFirst, $latestFirst);
        $this->assertStringNotContainsString('Sort Key', $latestFirst, $latestFirst);

        // 从真实可见集中取第 1501 条作为深页游标边界（offset 仅用于测试造样，业务查询全程 keyset）
        $cursorRow = DB::table('cans')
            ->whereIn('sea_id', [1, 2])
            ->where('visibility', Can::VISIBILITY_PUBLIC)
            ->where('author_user_id', '<>', $viewer)
            ->whereNotIn('author_user_id', $blocked)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->offset(1500)
            ->first(['id', 'created_at']);
        $this->assertNotNull($cursorRow, '样本中应存在真实深页游标记录');

        // 发现流 latest 深页（使用真实深页游标，核实走部分索引、无 Sort 且真实命中满页 21 行）
        $latestDeepSql = 'SELECT * FROM cans WHERE sea_id = ANY (?::smallint[]) AND visibility = ? AND author_user_id <> ? AND author_user_id <> ALL (?::uuid[]) '
            . 'AND created_at <= ? AND (created_at < ? OR id < ?) '
            . 'ORDER BY created_at DESC, id DESC LIMIT 21';
        $latestDeepBindings = ['{1,2}', Can::VISIBILITY_PUBLIC, $viewer, self::uuidArrayLiteral($blocked), (string) $cursorRow->created_at, (string) $cursorRow->created_at, (string) $cursorRow->id];
        $latestDeep = self::explainPlan($latestDeepSql, $latestDeepBindings);
        $this->assertStringContainsString('idx_cans_discovery_public', $latestDeep, $latestDeep);
        $this->assertStringNotContainsString('Sort Key', $latestDeep, $latestDeep);
        $this->assertCount(21, DB::select($latestDeepSql, $latestDeepBindings), '深页查询应真实返回满页 21 条记录');

        // 发现流 unanswered 首屏（过滤在序扫描上即时裁决，同样无 Sort）
        $unansweredFirst = self::explainPlan(
            'SELECT * FROM cans WHERE sea_id = ANY (?::smallint[]) AND visibility = ? AND author_user_id <> ? AND author_user_id <> ALL (?::uuid[]) '
            . 'AND allow_comment = ? AND reply_count = 0 '
            . 'ORDER BY created_at DESC, id DESC LIMIT 21',
            ['{1,2}', Can::VISIBILITY_PUBLIC, $viewer, self::uuidArrayLiteral($blocked), true],
        );
        $this->assertStringContainsString('idx_cans_discovery_public', $unansweredFirst, $unansweredFirst);
        $this->assertStringNotContainsString('Sort Key', $unansweredFirst, $unansweredFirst);

        // 评论定位双向翻页：既有 idx_comments_can_created 同时服务正排与倒排 keyset，无额外 Sort
        $canId = (string) DB::table('cans')->where('visibility', Can::VISIBILITY_PUBLIC)->value('id');
        DB::table('can_participants')->insertOrIgnore([
            'can_id' => $canId, 'user_id' => $authors[0],
            'scoped_token' => substr(hash('sha256', "$canId:{$authors[0]}"), 0, 16), 'identity_mode' => 'REAL',
        ]);
        $commentRows = [];
        for ($i = 0; $i < 800; $i++) {
            $commentRows[] = [
                'id' => UuidV7::generate(),
                'can_id' => $canId,
                'author_user_id' => $authors[0],
                'reply_to_id' => null,
                'content' => "定位样本评论 #$i",
                'status' => Comment::STATUS_NORMAL,
                'created_at' => sprintf('2026-12-14 10:00:00.%06d+00', $i * 1000),
            ];
        }
        DB::table('comments')->insert($commentRows);
        DB::statement('ANALYZE comments');

        // 取 800 条评论中段的真实锚点（offset 仅用于测试定位中间样本）
        $anchor = DB::table('comments')
            ->where('can_id', $canId)
            ->where('status', '<>', Comment::STATUS_DELETED)
            ->orderBy('created_at')
            ->orderBy('id')
            ->offset(400)
            ->first(['id', 'created_at']);
        $this->assertNotNull($anchor, '样本中应存在中段评论锚点');

        $contextNewerSql = 'SELECT * FROM comments WHERE can_id = ? AND status <> ? '
            . 'AND created_at >= ? AND (created_at > ? OR id > ?) '
            . 'ORDER BY created_at ASC, id ASC LIMIT 21';
        $contextBindings = [$canId, Comment::STATUS_DELETED, (string) $anchor->created_at, (string) $anchor->created_at, (string) $anchor->id];
        $contextNewer = self::explainPlan($contextNewerSql, $contextBindings);
        $this->assertStringContainsString('idx_comments_can_created', $contextNewer, $contextNewer);
        $this->assertStringNotContainsString('Sort Key', $contextNewer, $contextNewer);
        $this->assertCount(21, DB::select($contextNewerSql, $contextBindings), '较新侧应真实返回满页 21 条记录');

        $contextOlderSql = 'SELECT * FROM comments WHERE can_id = ? AND status <> ? '
            . 'AND created_at <= ? AND (created_at < ? OR id < ?) '
            . 'ORDER BY created_at DESC, id DESC LIMIT 21';
        $contextOlder = self::explainPlan($contextOlderSql, $contextBindings);
        $this->assertStringContainsString('idx_comments_can_created', $contextOlder, $contextOlder);
        $this->assertStringNotContainsString('Sort Key', $contextOlder, $contextOlder);
        $this->assertCount(21, DB::select($contextOlderSql, $contextBindings), '较旧侧应真实返回满页 21 条记录');
    }

    /** PostgreSQL 参数化数组字面量：DB::select 无法直接绑定 PHP 数组 */
    private static function uuidArrayLiteral(array $uuids): string
    {
        return '{' . implode(',', $uuids) . '}';
    }

    private static function explainPlan(string $sql, array $bindings): string
    {
        return implode("\n", array_map(
            static fn (object $row): string => (string) $row->{'QUERY PLAN'},
            DB::select('EXPLAIN (ANALYZE, BUFFERS) ' . $sql, $bindings),
        ));
    }

    private static function indexDefinition(string $name): string
    {
        return (string) (DB::table('pg_indexes')->where('schemaname', 'public')->where('indexname', $name)->value('indexdef') ?? '');
    }

    private static function phinxVersion(): int
    {
        return (int) DB::table('phinxlog')->orderByDesc('version')->value('version');
    }
}
