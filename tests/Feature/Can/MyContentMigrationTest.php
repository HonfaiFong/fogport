<?php

declare(strict_types=1);

namespace tests\Feature\Can;

use app\Modules\Can\Model\Can;
use app\Modules\Can\Model\Comment;
use app\support\UuidV7;
use Illuminate\Support\Facades\DB;
use tests\Support\IdentityTestApp;

/**
 * M7 个人中心索引迁移在真实 PostgreSQL 16 上的契约：
 * - 新建三张表的用户维度联合倒序索引及精确键序；
 * - 从 M6（20261209010000）升级、回滚至 M6、重放及全新建库；
 * - 在多账号、多海、同时间戳、活跃账号与高比例不可见数据上执行 EXPLAIN (ANALYZE, BUFFERS)，
 *   核实三条核心查询的首屏与深页计划均命中对应索引。
 */
final class MyContentMigrationTest extends CanTestCase
{
    private const int M6_VERSION = 20261209010000;

    protected function setUp(): void
    {
        IdentityTestApp::boot();
        self::resetSchema();
        parent::setUp();
    }

    public function testFreshDatabaseCreatesPersonalCenterIndexesWithExactKeyOrder(): void
    {
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());

        $cansIdx = self::indexDefinition('idx_cans_author_created');
        $this->assertStringContainsString('ON public.cans USING btree (author_user_id, created_at DESC, id DESC)', $cansIdx);

        $commentsIdx = self::indexDefinition('idx_comments_author_created');
        $this->assertStringContainsString('ON public.comments USING btree (author_user_id, created_at DESC, id DESC)', $commentsIdx);

        $likesIdx = self::indexDefinition('idx_can_likes_user_created');
        $this->assertStringContainsString('ON public.can_likes USING btree (user_id, created_at DESC, can_id DESC)', $likesIdx);
    }

    public function testMigrationUpgradesFromM6RollsBackCleanlyAndReplays(): void
    {
        // 回滚到 M6：本次新增索引全部消失，既有索引与业务表保持完整
        self::rollbackTo(self::M6_VERSION);
        $this->assertSame(self::M6_VERSION, self::phinxVersion());
        foreach (['idx_cans_author_created', 'idx_comments_author_created', 'idx_can_likes_user_created'] as $index) {
            $this->assertSame(0, self::indexCount($index), "$index 回滚到 M6 后应被删除");
        }
        foreach (['idx_cans_sea_created', 'idx_comments_can_created', 'idx_notifications_user_created'] as $existing) {
            $this->assertSame(1, self::indexCount($existing), "既有索引 $existing 不应受 M7 回滚影响");
        }

        // 从 M6 重放升级至 M7
        self::migrate();
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());
        foreach (['idx_cans_author_created', 'idx_comments_author_created', 'idx_can_likes_user_created'] as $index) {
            $this->assertSame(1, self::indexCount($index), "$index 重放后应存在");
        }
    }

    public function testFirstPageAndDeepPageQueryPlansUsePersonalCenterIndexes(): void
    {
        // 构造代表性数据：多海、50 个账号（含 1 个活跃目标账号）、同时间戳、高比例不可见记录
        $this->makeSea(1);
        $this->makeSea(2);
        $this->makeSea(3);

        $targetUser = UuidV7::generate();
        $blockedAuthor = UuidV7::generate();
        $otherUsers = array_map(static fn (): string => UuidV7::generate(), range(1, 48));

        // 1. 灌入 3000 条 cans（其中目标用户 180 条，含同时间戳与约 40% DELETED/PRIVATE/SHADOW_HIDDEN；他人含公开/暗隐藏/删除/拉黑作者）
        $canRows = [];
        $participantRows = [];
        $otherCanIds = [];
        $targetCanIds = [];
        $sameTs = '2026-12-14 08:30:00.123456+00';

        for ($i = 0; $i < 3000; $i++) {
            $canId = UuidV7::generate();
            $isTarget = $i < 180;
            $author = $isTarget
                ? $targetUser
                : ($i % 15 === 0 ? $blockedAuthor : $otherUsers[$i % count($otherUsers)]);

            $visibility = Can::VISIBILITY_PUBLIC;
            if ($isTarget) {
                $visibility = match ($i % 5) {
                    0 => Can::VISIBILITY_DELETED,
                    1 => Can::VISIBILITY_PRIVATE,
                    2 => Can::VISIBILITY_SHADOW_HIDDEN,
                    default => Can::VISIBILITY_PUBLIC,
                };
                $targetCanIds[] = $canId;
            } else {
                $visibility = match ($i % 6) {
                    0 => Can::VISIBILITY_DELETED,
                    1 => Can::VISIBILITY_SHADOW_HIDDEN,
                    2 => Can::VISIBILITY_PRIVATE,
                    default => Can::VISIBILITY_PUBLIC,
                };
                $otherCanIds[] = $canId;
            }

            $ts = ($isTarget && $i >= 80 && $i < 95)
                ? $sameTs
                : sprintf('2026-12-14 %02d:%02d:%02d.%06d+00', intdiv($i, 3600) % 24, intdiv($i % 3600, 60), $i % 60, ($i * 137) % 1000000);

            $canRows[] = [
                'id' => $canId,
                'sea_id' => ($i % 3) + 1,
                'author_user_id' => $author,
                'content' => "样本罐头 #$i",
                'visibility' => $visibility,
                'allow_comment' => true,
                'show_guardian' => false,
                'reply_count' => 0,
                'like_count' => 0,
                'created_at' => $ts,
                'updated_at' => $ts,
            ];
            $participantRows[] = [
                'can_id' => $canId,
                'user_id' => $author,
                'scoped_token' => substr(hash('sha256', "$canId:$author"), 0, 16),
                'identity_mode' => 'REAL',
                'persona_id' => null,
            ];
            if (count($canRows) === 500) {
                DB::table('cans')->insert($canRows);
                DB::table('can_participants')->insert($participantRows);
                $canRows = [];
                $participantRows = [];
            }
        }
        if ($canRows !== []) {
            DB::table('cans')->insert($canRows);
            DB::table('can_participants')->insert($participantRows);
        }

        // 2. 灌入 3000 条 comments（目标用户 220 条跨他人罐头，含高比例不可见父罐、同时间戳、部分折叠/删除；其余归其他用户）
        $commentParticipantRows = [];
        $commentRows = [];
        $seenParticipant = [];
        $targetCommentCursorRow = null;
        for ($i = 0; $i < 3000; $i++) {
            $isTarget = $i < 220;
            $canId = $isTarget
                ? $otherCanIds[$i % count($otherCanIds)]
                : $otherCanIds[($i * 7) % count($otherCanIds)];
            $author = $isTarget ? $targetUser : $otherUsers[$i % count($otherUsers)];
            $pKey = "$canId:$author";
            if (!isset($seenParticipant[$pKey])) {
                $seenParticipant[$pKey] = true;
                $commentParticipantRows[] = [
                    'can_id' => $canId,
                    'user_id' => $author,
                    'scoped_token' => substr(hash('sha256', "$canId:$author"), 0, 16),
                    'identity_mode' => 'REAL',
                    'persona_id' => null,
                ];
            }

            $commentId = UuidV7::generate();
            $ts = ($isTarget && $i >= 100 && $i < 115)
                ? $sameTs
                : sprintf('2026-12-14 %02d:%02d:%02d.%06d+00', 1 + (intdiv($i, 3600) % 22), intdiv($i % 3600, 60), $i % 60, ($i * 251) % 1000000);
            $status = match ($i % 10) {
                0 => Comment::STATUS_DELETED,
                1 => Comment::STATUS_FOLDED,
                default => Comment::STATUS_NORMAL,
            };

            $commentRows[] = [
                'id' => $commentId,
                'can_id' => $canId,
                'author_user_id' => $author,
                'reply_to_id' => null,
                'content' => "样本评论 #$i",
                'status' => $status,
                'created_at' => $ts,
            ];
            if ($isTarget && $i === 110) {
                $targetCommentCursorRow = ['ts' => $ts, 'id' => $commentId];
            }

            if (count($commentParticipantRows) >= 500) {
                DB::table('can_participants')->insertOrIgnore($commentParticipantRows);
                $commentParticipantRows = [];
            }
            if (count($commentRows) === 500) {
                DB::table('can_participants')->insertOrIgnore($commentParticipantRows);
                $commentParticipantRows = [];
                DB::table('comments')->insert($commentRows);
                $commentRows = [];
            }
        }
        if ($commentParticipantRows !== []) {
            DB::table('can_participants')->insertOrIgnore($commentParticipantRows);
        }
        if ($commentRows !== []) {
            DB::table('comments')->insert($commentRows);
        }

        // 3. 灌入 3000 条 can_likes（目标用户 220 条跨他人罐头，含高比例不可见父罐与同时间戳；其余归其他用户）
        $likeRows = [];
        $targetLikeCursorRow = null;
        for ($i = 0; $i < 3000; $i++) {
            $isTarget = $i < 220;
            $canId = $isTarget
                ? $otherCanIds[$i]
                : $otherCanIds[220 + ($i % (count($otherCanIds) - 220))];
            $userId = $isTarget ? $targetUser : $otherUsers[$i % count($otherUsers)];
            $ts = ($isTarget && $i >= 100 && $i < 115)
                ? $sameTs
                : sprintf('2026-12-14 %02d:%02d:%02d.%06d+00', 2 + (intdiv($i, 3600) % 21), intdiv($i % 3600, 60), $i % 60, ($i * 313) % 1000000);

            $likeRows[] = [
                'can_id' => $canId,
                'user_id' => $userId,
                'created_at' => $ts,
            ];
            if ($isTarget && $i === 110) {
                $targetLikeCursorRow = ['ts' => $ts, 'can_id' => $canId];
            }
            if (count($likeRows) === 500) {
                DB::table('can_likes')->insertOrIgnore($likeRows);
                $likeRows = [];
            }
        }
        if ($likeRows !== []) {
            DB::table('can_likes')->insertOrIgnore($likeRows);
        }

        DB::statement('ANALYZE cans');
        DB::statement('ANALYZE comments');
        DB::statement('ANALYZE can_likes');

        // ---- EXPLAIN (ANALYZE, BUFFERS)：我发布的（首屏 + 深页） ----
        $myCansFirst = self::explainPlan(
            'SELECT * FROM cans WHERE cans.author_user_id = ? AND cans.visibility != ? AND (cans.visibility = ? OR cans.author_user_id = ?) ORDER BY cans.created_at DESC, cans.id DESC LIMIT 21',
            [$targetUser, Can::VISIBILITY_DELETED, Can::VISIBILITY_PUBLIC, $targetUser],
        );
        $this->assertStringContainsString('idx_cans_author_created', $myCansFirst, $myCansFirst);
        $this->assertStringNotContainsString('Sort Key', $myCansFirst, $myCansFirst);

        $myCansDeep = self::explainPlan(
            'SELECT * FROM cans WHERE cans.author_user_id = ? AND cans.visibility != ? AND (cans.visibility = ? OR cans.author_user_id = ?) AND cans.created_at <= ? AND (cans.created_at < ? OR cans.id < ?) ORDER BY cans.created_at DESC, cans.id DESC LIMIT 21',
            [$targetUser, Can::VISIBILITY_DELETED, Can::VISIBILITY_PUBLIC, $targetUser, $sameTs, $sameTs, $targetCanIds[90]],
        );
        $this->assertStringContainsString('idx_cans_author_created', $myCansDeep, $myCansDeep);
        $this->assertStringNotContainsString('Sort Key', $myCansDeep, $myCansDeep);

        // ---- EXPLAIN (ANALYZE, BUFFERS)：我的评论（首屏 + 深页） ----
        $myCommentsFirst = self::explainPlan(
            'SELECT comments.*, visible_cans.sea_id AS parent_sea_id, visible_cans.author_user_id AS parent_author_user_id, visible_cans.content AS parent_content '
            . 'FROM comments INNER JOIN (SELECT cans.id, cans.sea_id, cans.author_user_id, cans.content FROM cans WHERE cans.visibility != ? AND (cans.visibility = ? OR cans.author_user_id = ?) AND cans.author_user_id NOT IN (?)) AS visible_cans '
            . 'ON visible_cans.id = comments.can_id '
            . 'WHERE comments.author_user_id = ? AND comments.status != ? '
            . 'ORDER BY comments.created_at DESC, comments.id DESC LIMIT 21',
            [Can::VISIBILITY_DELETED, Can::VISIBILITY_PUBLIC, $targetUser, $blockedAuthor, $targetUser, Comment::STATUS_DELETED],
        );
        $this->assertStringContainsString('idx_comments_author_created', $myCommentsFirst, $myCommentsFirst);
        $this->assertStringNotContainsString('Sort Key', $myCommentsFirst, $myCommentsFirst);

        $this->assertNotNull($targetCommentCursorRow);
        $myCommentsDeep = self::explainPlan(
            'SELECT comments.*, visible_cans.sea_id AS parent_sea_id, visible_cans.author_user_id AS parent_author_user_id, visible_cans.content AS parent_content '
            . 'FROM comments INNER JOIN (SELECT cans.id, cans.sea_id, cans.author_user_id, cans.content FROM cans WHERE cans.visibility != ? AND (cans.visibility = ? OR cans.author_user_id = ?) AND cans.author_user_id NOT IN (?)) AS visible_cans '
            . 'ON visible_cans.id = comments.can_id '
            . 'WHERE comments.author_user_id = ? AND comments.status != ? '
            . 'AND comments.created_at <= ? AND (comments.created_at < ? OR comments.id < ?) '
            . 'ORDER BY comments.created_at DESC, comments.id DESC LIMIT 21',
            [Can::VISIBILITY_DELETED, Can::VISIBILITY_PUBLIC, $targetUser, $blockedAuthor, $targetUser, Comment::STATUS_DELETED, $targetCommentCursorRow['ts'], $targetCommentCursorRow['ts'], $targetCommentCursorRow['id']],
        );
        $this->assertStringContainsString('idx_comments_author_created', $myCommentsDeep, $myCommentsDeep);
        $this->assertStringNotContainsString('Sort Key', $myCommentsDeep, $myCommentsDeep);

        // ---- EXPLAIN (ANALYZE, BUFFERS)：我的共鸣（首屏 + 深页） ----
        $myLikesFirst = self::explainPlan(
            'SELECT cans.*, can_likes.created_at AS liked_at FROM cans '
            . 'INNER JOIN can_likes ON can_likes.can_id = cans.id AND can_likes.user_id = ? '
            . 'WHERE cans.visibility != ? AND (cans.visibility = ? OR cans.author_user_id = ?) AND cans.author_user_id NOT IN (?) '
            . 'ORDER BY can_likes.created_at DESC, can_likes.can_id DESC LIMIT 21',
            [$targetUser, Can::VISIBILITY_DELETED, Can::VISIBILITY_PUBLIC, $targetUser, $blockedAuthor],
        );
        $this->assertStringContainsString('idx_can_likes_user_created', $myLikesFirst, $myLikesFirst);
        $this->assertStringNotContainsString('Sort Key', $myLikesFirst, $myLikesFirst);

        $this->assertNotNull($targetLikeCursorRow);
        $myLikesDeep = self::explainPlan(
            'SELECT cans.*, can_likes.created_at AS liked_at FROM cans '
            . 'INNER JOIN can_likes ON can_likes.can_id = cans.id AND can_likes.user_id = ? '
            . 'WHERE cans.visibility != ? AND (cans.visibility = ? OR cans.author_user_id = ?) AND cans.author_user_id NOT IN (?) '
            . 'AND can_likes.created_at <= ? AND (can_likes.created_at < ? OR can_likes.can_id < ?) '
            . 'ORDER BY can_likes.created_at DESC, can_likes.can_id DESC LIMIT 21',
            [$targetUser, Can::VISIBILITY_DELETED, Can::VISIBILITY_PUBLIC, $targetUser, $blockedAuthor, $targetLikeCursorRow['ts'], $targetLikeCursorRow['ts'], $targetLikeCursorRow['can_id']],
        );
        $this->assertStringContainsString('idx_can_likes_user_created', $myLikesDeep, $myLikesDeep);
        $this->assertStringNotContainsString('Sort Key', $myLikesDeep, $myLikesDeep);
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
