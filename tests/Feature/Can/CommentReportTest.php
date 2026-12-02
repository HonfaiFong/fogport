<?php

declare(strict_types=1);

namespace tests\Feature\Can;

use app\Modules\Safety\Service\BlockService;
use app\Modules\Safety\Service\ReportService;
use app\Modules\Safety\Service\TargetRegistry;
use app\support\UuidV7;
use Illuminate\Support\Facades\DB;
use support\Container;
use Webman\Event\Event;

/**
 * COMMENT 载体接真实 Safety 链路（生产装配的 TargetRegistry）：
 * 解析复用评论可见性（折叠 / 删除 / 拉黑 / 父罐不可见 → 404）、固定脱敏标签；
 * 达阈值自动处置 NORMAL → FOLDED 且 reply_count 同事务 -1。
 */
final class CommentReportTest extends CanTestCase
{
    private ReportService $reports;

    protected function setUp(): void
    {
        parent::setUp();
        // 生产装配的 TargetRegistry 已注册真实 CAN / COMMENT 解析器与处置器
        $this->reports = new ReportService(
            Container::get(TargetRegistry::class),
            $this->facade,
            (int) config('safety.auto_moderation_threshold'),
        );
    }

    public function testReportResolvesVisibleCommentWithFixedLabel(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $canId = $this->createCanViaHttp($alice)['id'];
        $comment = $this->postJson($alice, "/v1/cans/$canId/comments", ['content' => '被举报的评论', 'identity_mode' => 'REAL'], 201);

        $result = $this->reports->submit($bob['id'], 'COMMENT', $comment['id'], 'HARASSMENT');
        $this->assertSame(1, $result['status']);
        $row = DB::table('reports')->where('target_id', $comment['id'])->first();
        $this->assertSame($alice['id'], $row->target_user_id);

        // 穿透拉黑评论载体：固定脱敏标签
        $blocks = new BlockService(Container::get(TargetRegistry::class));
        $view = $blocks->blockByTarget($bob['id'], 'COMMENT', $comment['id']);
        $this->assertSame('COMMENT', $view['source_type']);
        $this->assertSame('一条评论', $view['display_label']);
    }

    public function testInvisibleCommentCannotBeReported(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $canId = $this->createCanViaHttp($alice)['id'];
        $normal = $this->postJson($alice, "/v1/cans/$canId/comments", ['content' => '正常', 'identity_mode' => 'REAL'], 201);
        $folded = $this->postJson($alice, "/v1/cans/$canId/comments", ['content' => '将折叠', 'identity_mode' => 'REAL'], 201);
        $deleted = $this->postJson($alice, "/v1/cans/$canId/comments", ['content' => '将删除', 'identity_mode' => 'REAL'], 201);
        DB::table('comments')->where('id', $folded['id'])->update(['status' => 2]);
        DB::table('comments')->where('id', $deleted['id'])->update(['status' => 3]);

        // 折叠 / 删除 / 不存在 → 解析 null → 404
        foreach ([$folded['id'], $deleted['id'], UuidV7::generate()] as $targetId) {
            $this->assertBusinessError(
                fn () => $this->reports->submit($bob['id'], 'COMMENT', $targetId, 'YP'),
                10004, 404, "不可见评论 $targetId",
            );
        }
        // 父罐 PRIVATE：评论对他人不可解析
        $privateCan = $this->createCanViaHttp($alice, ['visibility' => 'PRIVATE'])['id'];
        $private = $this->postJson($alice, "/v1/cans/$privateCan/comments", ['content' => '私有', 'identity_mode' => 'REAL'], 201);
        $this->assertBusinessError(
            fn () => $this->reports->submit($bob['id'], 'COMMENT', $private['id'], 'YP'),
            10004, 404, '私有罐评论',
        );
        // 评论作者被拉黑 → 不可解析
        $carol = $this->makeCanUser();
        $carolComment = $this->postJson($carol, "/v1/cans/$canId/comments", ['content' => 'carol', 'identity_mode' => 'REAL'], 201);
        $this->blocks->blockUsersInternal($bob['id'], $carol['id'], 'CAN', '一条罐头');
        $this->assertBusinessError(
            fn () => $this->reports->submit($bob['id'], 'COMMENT', $carolComment['id'], 'YP'),
            10004, 404, '拉黑作者评论',
        );
        $this->assertSame(0, (int) DB::table('reports')->count());
    }

    public function testThresholdModerationFoldsCommentAndDecrementsReplyCount(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $commenter = $this->makeCanUser();
        $reporter = $this->makeCanUser(trustScore: 100);
        $canId = $this->createCanViaHttp($alice)['id'];
        $comment = $this->postJson($commenter, "/v1/cans/$canId/comments", ['content' => '将被折叠', 'identity_mode' => 'REAL'], 201);
        $this->assertSame(1, (int) DB::table('cans')->where('id', $canId)->value('reply_count'));

        $events = [];
        $listenerId = Event::on('safety.content_auto_moderated', static function (array $payload) use (&$events): void {
            $events[] = $payload;
        });

        // 权重 100 直接达阈值：评论折叠 + reply_count -1 同事务完成，举报结案
        $result = $this->reports->submit($reporter['id'], 'COMMENT', $comment['id'], 'YP');
        $this->assertSame(2, $result['status']);
        $this->assertSame(2, (int) DB::table('comments')->where('id', $comment['id'])->value('status'));
        $this->assertSame(0, (int) DB::table('cans')->where('id', $canId)->value('reply_count'), '折叠后 reply_count 同事务 -1');
        $this->assertSame(0, (int) DB::table('reports')->where('status', 1)->count());
        $this->assertSame([['target_type' => 'COMMENT', 'target_id' => $comment['id'], 'action' => 'FOLDED']], $events);

        Event::off('safety.content_auto_moderated', $listenerId);
    }
}
