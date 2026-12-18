<?php

declare(strict_types=1);

namespace tests\Feature\Can;

use app\exception\ErrorCode;
use app\Modules\Identity\Service\TicketStore;
use app\support\KeysetCursor;
use app\support\UuidV7;
use Illuminate\Support\Facades\DB;
use tests\Support\HttpResponse;
use Throwable;

/**
 * 评论精准定位与双向翻页（M8）完整集成契约（真实 PostgreSQL + Redis + HttpKernel 路由栈）：
 * - 鉴权、radius / direction / cursor / limit 严格查询参数白名单与边界；
 * - 锚点不可定位统一 404：跨罐伪造、已删、折叠、拉黑作者、父罐不可见、形状非法；
 * - 首条 / 尾条 / 中间锚点 radius 语义（前后各 radius 条、锚点一次、探测行不出站、游标 null 边界）；
 * - M6 通知与 M7 我的评论两种入口定位同一目标；
 * - 同微秒不同 ID 的稳定排序与无重复遗漏双向翻页；
 * - 翻页间删除与拉黑、折叠占位、引用被拉黑清空、分身软删与注销渲染；
 * - 原单罐游标 / 跨方向 / 跨罐 / 跨账号游标拒绝，定位 SQL 次数不随页深增长。
 */
final class CommentContextTest extends CanTestCase
{
    public function testAuthAndParamBoundaryValidation(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('ctx-auth-alice');
        $bob = $this->makeCanUser('ctx-auth-bob');
        $can = $this->createCanViaHttp($alice);
        $comment = $this->commentViaHttp($bob, $can['id']);

        // 1) 未登录 401
        $resp = $this->kernel()->request('GET', "/v1/cans/{$can['id']}/comments/{$comment['id']}/context");
        $this->assertSame(401, $resp->status(), '未登录定位应 401');
        $resp = $this->kernel()->request('GET', "/v1/cans/{$can['id']}/comments/context-page?direction=older&cursor=x");
        $this->assertSame(401, $resp->status(), '未登录翻页应 401');

        // 2) context 严格白名单：未知参数 / radius 越界一律 400；radius=1 与 radius=20 合法
        foreach ([
            "/v1/cans/{$can['id']}/comments/{$comment['id']}/context?limit=5",
            "/v1/cans/{$can['id']}/comments/{$comment['id']}/context?cursor=abc",
            "/v1/cans/{$can['id']}/comments/{$comment['id']}/context?direction=older",
            "/v1/cans/{$can['id']}/comments/{$comment['id']}/context?radius=0",
            "/v1/cans/{$can['id']}/comments/{$comment['id']}/context?radius=-1",
            "/v1/cans/{$can['id']}/comments/{$comment['id']}/context?radius=21",
            "/v1/cans/{$can['id']}/comments/{$comment['id']}/context?radius=abc",
            "/v1/cans/{$can['id']}/comments/{$comment['id']}/context?radius=1.5",
            "/v1/cans/{$can['id']}/comments/{$comment['id']}/context?radius[]=3",
        ] as $path) {
            $resp = $this->getRaw($alice, $path);
            $this->assertSame(400, $resp->status(), "$path 应 400: " . $resp->rawBody());
            $this->assertSame(ErrorCode::INVALID_PARAM, $resp->json()['code']);
        }
        $this->assertSame(200, $this->getRaw($alice, "/v1/cans/{$can['id']}/comments/{$comment['id']}/context?radius=1")->status());
        $this->assertSame(200, $this->getRaw($alice, "/v1/cans/{$can['id']}/comments/{$comment['id']}/context?radius=20")->status());

        // 3) context-page 严格白名单：direction 必填枚举、cursor 必填、limit 范围与未知参数
        foreach ([
            "/v1/cans/{$can['id']}/comments/context-page",
            "/v1/cans/{$can['id']}/comments/context-page?direction=older",
            "/v1/cans/{$can['id']}/comments/context-page?cursor=abc",
            "/v1/cans/{$can['id']}/comments/context-page?direction=both&cursor=abc",
            "/v1/cans/{$can['id']}/comments/context-page?direction=OLDER&cursor=abc",
            "/v1/cans/{$can['id']}/comments/context-page?direction[]=older&cursor=abc",
            "/v1/cans/{$can['id']}/comments/context-page?direction=older&cursor[]=abc",
            "/v1/cans/{$can['id']}/comments/context-page?direction=older&cursor=abc&limit=0",
            "/v1/cans/{$can['id']}/comments/context-page?direction=older&cursor=abc&limit=51",
            "/v1/cans/{$can['id']}/comments/context-page?direction=older&cursor=abc&limit=abc",
            "/v1/cans/{$can['id']}/comments/context-page?direction=older&cursor=abc&radius=3",
        ] as $path) {
            $resp = $this->getRaw($alice, $path);
            $this->assertSame(400, $resp->status(), "$path 应 400: " . $resp->rawBody());
            $this->assertSame(ErrorCode::INVALID_PARAM, $resp->json()['code']);
        }

        // 4) 缺省 radius（10）合法返回；单罐评论列表结构不变（回归）
        $context = $this->getJsonData($bob, "/v1/cans/{$can['id']}/comments/{$comment['id']}/context");
        $this->assertSame($comment['id'], $context['anchor_id']);
        $this->assertSame([$comment['id']], array_column($context['items'], 'id'));
        $this->assertNull($context['older_cursor']);
        $this->assertNull($context['newer_cursor']);
        $legacy = $this->getJsonData($bob, "/v1/cans/{$can['id']}/comments?limit=5");
        $this->assertSame([$comment['id']], array_column($legacy['items'], 'id'));
        $this->assertNull($legacy['next_cursor']);
    }

    public function testAnchorIsUniformlyNotFoundForInvisibleTargets(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('ctx-404-alice');
        $bob = $this->makeCanUser('ctx-404-bob');

        $visibleCan = $this->createCanViaHttp($alice);
        $target = $this->commentViaHttp($bob, $visibleCan['id'], ['content' => '定位目标']);
        $foreignCan = $this->createCanViaHttp($alice);
        $foreignComment = $this->commentViaHttp($bob, $foreignCan['id'], ['content' => '别罐评论']);
        $deleted = $this->commentViaHttp($bob, $visibleCan['id'], ['content' => '将被删除']);
        DB::table('comments')->where('id', $deleted['id'])->update(['status' => 3]);
        $folded = $this->commentViaHttp($bob, $visibleCan['id'], ['content' => '将被折叠']);
        DB::table('comments')->where('id', $folded['id'])->update(['status' => 2]);

        // 跨罐伪造 / 已删 / 折叠 / 未知 / 形状非法统一 404 COMMENT_NOT_FOUND（不泄露隐藏原因）
        $notFoundPaths = [
            "/v1/cans/{$visibleCan['id']}/comments/{$foreignComment['id']}/context",
            "/v1/cans/{$visibleCan['id']}/comments/{$deleted['id']}/context",
            "/v1/cans/{$visibleCan['id']}/comments/{$folded['id']}/context",
            '/v1/cans/' . $visibleCan['id'] . '/comments/' . UuidV7::generate() . '/context',
            "/v1/cans/{$visibleCan['id']}/comments/not-a-uuid/context",
        ];
        foreach ($notFoundPaths as $path) {
            $resp = $this->getRaw($alice, $path);
            $this->assertSame(404, $resp->status(), "$path 应统一 404: " . $resp->rawBody());
            $this->assertSame(ErrorCode::COMMENT_NOT_FOUND, $resp->json()['code']);
        }

        // 拉黑作者锚点 404；解除后恢复
        $block = $this->blocks->blockUsersInternal($alice['id'], $bob['id'], 'USER', '测试用户');
        $resp = $this->getRaw($alice, "/v1/cans/{$visibleCan['id']}/comments/{$target['id']}/context");
        $this->assertSame(404, $resp->status(), '拉黑作者锚点应 404');
        $this->blocks->unblock($alice['id'], (string) $block['id']);
        $this->assertSame(200, $this->getRaw($alice, "/v1/cans/{$visibleCan['id']}/comments/{$target['id']}/context")->status());

        // 父罐不可见（私密 / 已删 / 拉黑作者 / 未知罐）404 CAN_NOT_FOUND；
        // 每个罐内的锚点在隐藏前真实存在，避免错误罐锚点先触发「评论不存在」
        $privateCan = $this->createCanViaHttp($alice, ['visibility' => 'PRIVATE']);
        $privateComment = $this->commentViaHttp($alice, $privateCan['id'], ['content' => '私密罐内评论']);
        $deletedCan = $this->createCanViaHttp($alice);
        $deletedCanComment = $this->commentViaHttp($alice, $deletedCan['id'], ['content' => '将删罐内评论']);
        $this->deleteCanViaHttp($alice, $deletedCan['id']);
        $blockedCan = $this->createCanViaHttp($bob);
        $blockedCanComment = $this->commentViaHttp($bob, $blockedCan['id'], ['content' => '乙罐内评论']);
        $this->blocks->blockUsersInternal($alice['id'], $bob['id'], 'USER', '测试用户');
        foreach ([
            [$bob, "/v1/cans/{$privateCan['id']}/comments/{$privateComment['id']}/context"],
            [$bob, "/v1/cans/{$deletedCan['id']}/comments/{$deletedCanComment['id']}/context"],
            [$alice, "/v1/cans/{$blockedCan['id']}/comments/{$blockedCanComment['id']}/context"],
            [$alice, '/v1/cans/' . UuidV7::generate() . "/comments/{$target['id']}/context"],
        ] as [$viewer, $path]) {
            $resp = $this->getRaw($viewer, $path);
            $this->assertSame(404, $resp->status(), "$path 父罐不可见应 404: " . $resp->rawBody());
            $this->assertSame(ErrorCode::CAN_NOT_FOUND, $resp->json()['code']);
        }
    }

    public function testRadiusSemanticsForFirstMiddleLastAnchor(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('ctx-radius-alice');
        $can = $this->createCanViaHttp($alice);
        $ids = $this->seedCommentsAt($alice['id'], $can['id'], 25);

        // 中间锚点：radius 缺省 10 → 前后各 10 + 锚点 = 21 条（探测行不出站），旧→新，锚点恰一次
        $anchor = $ids[12];
        $context = $this->getJsonData($alice, "/v1/cans/{$can['id']}/comments/{$anchor}/context");
        $this->assertSame($anchor, $context['anchor_id']);
        $this->assertSame(array_slice($ids, 2, 21), array_column($context['items'], 'id'));
        $this->assertSame(1, count(array_keys(array_column($context['items'], 'id'), $anchor)), '锚点只出现一次');
        $this->assertSame($anchor, $context['items'][10]['id']);
        $this->assertNotNull($context['older_cursor']);
        $this->assertNotNull($context['newer_cursor']);

        // radius=3 → 前后各 3 + 锚点 = 7 条
        $context3 = $this->getJsonData($alice, "/v1/cans/{$can['id']}/comments/{$anchor}/context?radius=3");
        $this->assertSame(array_slice($ids, 9, 7), array_column($context3['items'], 'id'));

        // 首条锚点：older_cursor 为 null，newer_cursor 有值（新侧还有探测行）
        $first = $this->getJsonData($alice, "/v1/cans/{$can['id']}/comments/{$ids[0]}/context?radius=2");
        $this->assertNull($first['older_cursor']);
        $this->assertNotNull($first['newer_cursor']);
        $this->assertSame(array_slice($ids, 0, 3), array_column($first['items'], 'id'));

        // 尾条锚点：older_cursor 有值，newer_cursor 为 null
        $last = $this->getJsonData($alice, "/v1/cans/{$can['id']}/comments/{$ids[24]}/context?radius=2");
        $this->assertNotNull($last['older_cursor']);
        $this->assertNull($last['newer_cursor']);
        $this->assertSame(array_slice($ids, 22, 3), array_column($last['items'], 'id'));

        // 评论总数少于 2*radius+1：单页全量且两侧游标为 null
        $smallCan = $this->createCanViaHttp($alice);
        $smallIds = $this->seedCommentsAt($alice['id'], $smallCan['id'], 3);
        $small = $this->getJsonData($alice, "/v1/cans/{$smallCan['id']}/comments/{$smallIds[1]}/context?radius=10");
        $this->assertSame($smallIds, array_column($small['items'], 'id'));
        $this->assertNull($small['older_cursor']);
        $this->assertNull($small['newer_cursor']);

        // 原单罐评论列表行为不变（回归）：旧→新 keyset
        $legacy = $this->getJsonData($alice, "/v1/cans/{$can['id']}/comments?limit=5");
        $this->assertSame(array_slice($ids, 0, 5), array_column($legacy['items'], 'id'));
        $this->assertIsString($legacy['next_cursor']);
    }

    public function testNotificationAndMyCommentsEntriesLocateSameTarget(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('ctx-entry-alice');
        $bob = $this->makeCanUser('ctx-entry-bob');
        $can = $this->createCanViaHttp($alice);
        $contextIds = $this->seedCommentsAt($alice['id'], $can['id'], 5);
        $targetId = $this->commentViaHttp($bob, $can['id'], ['content' => '乙的回应'])['id'];

        // M6 通知入口：通知 target 给出 {can_id, comment_id}
        $notifications = $this->getJsonData($alice, '/v1/notifications?limit=50');
        $target = null;
        foreach ($notifications['items'] as $item) {
            if (($item['target']['comment_id'] ?? null) === $targetId) {
                $target = $item['target'];
            }
        }
        $this->assertNotNull($target, '乙的评论应产生甲的 CAN_COMMENTED 通知');
        $this->assertSame($can['id'], $target['can_id']);

        // 两种入口定位同一目标：锚点一致、上下文一致（读者不同但可见集合相同）
        $viaNotification = $this->getJsonData($alice, "/v1/cans/{$target['can_id']}/comments/{$target['comment_id']}/context?radius=2");
        $myComments = $this->getJsonData($bob, '/v1/me/comments?limit=50');
        $myEntry = null;
        foreach ($myComments['items'] as $entry) {
            if ($entry['comment']['id'] === $targetId) {
                $myEntry = $entry;
            }
        }
        $this->assertNotNull($myEntry);
        $this->assertSame($can['id'], $myEntry['can']['id']);
        $viaMyComments = $this->getJsonData($bob, "/v1/cans/{$myEntry['can']['id']}/comments/{$myEntry['comment']['id']}/context?radius=2");
        $this->assertSame($targetId, $viaNotification['anchor_id']);
        $this->assertSame($viaNotification['anchor_id'], $viaMyComments['anchor_id']);
        $this->assertSame(array_column($viaNotification['items'], 'id'), array_column($viaMyComments['items'], 'id'));
        $this->assertSame([$contextIds[3], $contextIds[4], $targetId], array_column($viaNotification['items'], 'id'));
    }

    public function testSameMicrosecondStableOrderingAndAnchorBoundaries(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('ctx-samets-alice');
        $can = $this->createCanViaHttp($alice);

        // 六条评论同一微秒：UUIDv7 同毫秒随机段无序，先排序再落库；id 字节序裁决排序（PG uuid 与 hex 字节序一致）
        $generated = array_map(static fn (): string => UuidV7::generate(), range(1, 6));
        sort($generated);
        $sameTs = '2026-12-10 08:00:00.666666+00';
        $ids = [];
        foreach ($generated as $index => $id) {
            DB::table('comments')->insert([
                'id' => $id,
                'can_id' => $can['id'],
                'author_user_id' => $alice['id'],
                'reply_to_id' => null,
                'content' => "同微秒评论 $index",
                'status' => 1,
                'created_at' => $sameTs,
            ]);
            $ids[] = $id;
        }

        // 半径 1 时同微秒锚点两侧均有探测行（各侧 ≥2 条）：游标取可见边界项
        $context = $this->getJsonData($alice, "/v1/cans/{$can['id']}/comments/{$ids[2]}/context?radius=1");
        $this->assertSame([$ids[1], $ids[2], $ids[3]], array_column($context['items'], 'id'), '同微秒按 id 稳定排序');
        $this->assertNotNull($context['older_cursor']);
        $this->assertNotNull($context['newer_cursor']);
        $mirror = $this->getJsonData($alice, "/v1/cans/{$can['id']}/comments/{$ids[3]}/context?radius=1");
        $this->assertSame([$ids[2], $ids[3], $ids[4]], array_column($mirror['items'], 'id'));
        $this->assertNotNull($mirror['older_cursor']);
        $this->assertNotNull($mirror['newer_cursor']);

        // 游标严格不含边界：从两侧游标各翻一页恰好补齐上下文之外的评论
        $olderPage = $this->getJsonData($alice, "/v1/cans/{$can['id']}/comments/context-page?direction=older&limit=10&cursor=" . urlencode((string) $context['older_cursor']));
        $this->assertSame([$ids[0]], array_column($olderPage['items'], 'id'));
        $newerPage = $this->getJsonData($alice, "/v1/cans/{$can['id']}/comments/context-page?direction=newer&limit=10&cursor=" . urlencode((string) $context['newer_cursor']));
        $this->assertSame([$ids[4], $ids[5]], array_column($newerPage['items'], 'id'));

        // 同微秒边界锚点：首条 older_cursor null、末条 newer_cursor null（严格比较不越界）
        $firstEdge = $this->getJsonData($alice, "/v1/cans/{$can['id']}/comments/{$ids[0]}/context?radius=2");
        $this->assertNull($firstEdge['older_cursor']);
        $lastEdge = $this->getJsonData($alice, "/v1/cans/{$can['id']}/comments/{$ids[5]}/context?radius=2");
        $this->assertNull($lastEdge['newer_cursor']);
    }

    public function testBidirectionalPagingConcatenatesWithoutGapOrDuplication(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('ctx-page-alice');
        $bob = $this->makeCanUser('ctx-page-bob');
        $can = $this->createCanViaHttp($bob);
        $ids = $this->seedCommentsAt($bob['id'], $can['id'], 30);
        $indexOf = array_flip($ids);

        // radius=2 定位中间锚点后，older/newer 各以 limit=3 连续翻页到尽头
        $anchor = $ids[15];
        $context = $this->getJsonData($alice, "/v1/cans/{$can['id']}/comments/{$anchor}/context?radius=2");

        $olderIds = [];
        $olderCursor = $context['older_cursor'];
        $this->assertNotNull($olderCursor);
        while ($olderCursor !== null) {
            $page = $this->getJsonData(
                $alice,
                "/v1/cans/{$can['id']}/comments/context-page?direction=older&limit=3&cursor=" . urlencode($olderCursor),
            );
            $pageIds = array_column($page['items'], 'id');
            // 页内旧→新且是全集中的连续切片（旧端相邻上一页 / 上下文边界）
            $this->assertSame(
                array_slice($ids, (int) $indexOf[$pageIds[0]], count($pageIds)),
                $pageIds,
                'older 页必须按旧→新连续排列',
            );
            $olderIds = [...$pageIds, ...$olderIds];
            $olderCursor = $page['next_cursor'];
        }

        $newerIds = [];
        $newerCursor = $context['newer_cursor'];
        $this->assertNotNull($newerCursor);
        while ($newerCursor !== null) {
            $page = $this->getJsonData(
                $alice,
                "/v1/cans/{$can['id']}/comments/context-page?direction=newer&limit=3&cursor=" . urlencode($newerCursor),
            );
            $pageIds = array_column($page['items'], 'id');
            $this->assertSame(
                array_slice($ids, (int) $indexOf[$pageIds[0]], count($pageIds)),
                $pageIds,
                'newer 页必须按旧→新连续排列',
            );
            $newerIds = [...$newerIds, ...$pageIds];
            $newerCursor = $page['next_cursor'];
        }

        // 完整拼接：上下文可见项 + 两侧翻页 = 全部 30 条，无重复无遗漏、顺序一致
        $contextIds = array_column($context['items'], 'id');
        $this->assertSame($ids, [...$olderIds, ...$contextIds, ...$newerIds]);
        $this->assertSame(count($ids), count(array_unique([...$olderIds, ...$contextIds, ...$newerIds])));

        // 单次大 limit 直达尽头：严格不含边界（older_cursor 指向上下文最旧可见项 ids[13]），
        // 本页返回更旧的 13 条且游标为 null
        $singleOlderPage = $this->getJsonData(
            $alice,
            "/v1/cans/{$can['id']}/comments/context-page?direction=older&limit=50&cursor=" . urlencode((string) $context['older_cursor']),
        );
        $this->assertSame(array_slice($ids, 0, 13), array_column($singleOlderPage['items'], 'id'));
        $this->assertNull($singleOlderPage['next_cursor']);
    }

    public function testPagingReflectsDeletionAndBlockBetweenRequests(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('ctx-del-alice');
        $bob = $this->makeCanUser('ctx-del-bob');
        $carol = $this->makeCanUser('ctx-del-carol');
        $can = $this->createCanViaHttp($bob);
        $ids = $this->seedCommentsAt($bob['id'], $can['id'], 10);
        $carolComment = $this->commentViaHttp($carol, $can['id'], ['content' => '丙的补充评论']);

        // 锚点 ids[5] radius=2：可见 older 游标 = ids[3]，newer 游标 = ids[7]（各保留探测行之外的最近两条）
        $context = $this->getJsonData($alice, "/v1/cans/{$can['id']}/comments/{$ids[5]}/context?radius=2");
        $this->assertSame(array_slice($ids, 3, 5), array_column($context['items'], 'id'));

        // 翻页间删除：ids[0] 删除后 older 页排除该行（keyset 从边界严格继续，无假空页）
        DB::table('comments')->where('id', $ids[0])->update(['status' => 3]);
        $olderPage = $this->getJsonData(
            $alice,
            "/v1/cans/{$can['id']}/comments/context-page?direction=older&limit=10&cursor=" . urlencode((string) $context['older_cursor']),
        );
        $this->assertSame([$ids[1], $ids[2]], array_column($olderPage['items'], 'id'), '翻页间删除的评论被排除');
        $this->assertNull($olderPage['next_cursor']);

        // 翻页间拉黑：newer 页先含丙，甲拉黑丙后同游标重翻排除丙
        $newerPage = $this->getJsonData(
            $alice,
            "/v1/cans/{$can['id']}/comments/context-page?direction=newer&limit=10&cursor=" . urlencode((string) $context['newer_cursor']),
        );
        $this->assertSame([$ids[8], $ids[9], $carolComment['id']], array_column($newerPage['items'], 'id'));
        $block = $this->blocks->blockUsersInternal($alice['id'], $carol['id'], 'USER', '测试用户');
        $afterBlock = $this->getJsonData(
            $alice,
            "/v1/cans/{$can['id']}/comments/context-page?direction=newer&limit=10&cursor=" . urlencode((string) $context['newer_cursor']),
        );
        $this->assertSame([$ids[8], $ids[9]], array_column($afterBlock['items'], 'id'), '翻页间拉黑作者被库侧排除');
        $this->blocks->unblock($alice['id'], (string) $block['id']);
    }

    public function testRenderingFollowsExistingFoldBlockReplyAndIdentityRules(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('ctx-render-alice');
        $bob = $this->makeCanUser('ctx-render-bob');
        $carol = $this->makeCanUser('ctx-render-carol');
        $can = $this->createCanViaHttp($alice);
        // 分身评论放独立罐（同一罐内身份锁定，乙在该罐首条为真身，不能切换分身）
        $personaCan = $this->createCanViaHttp($alice);
        $persona = $this->personas->create($bob['id'], '浪里白条', 'av-2', '雀跃');

        $c1 = $this->commentViaHttp($bob, $can['id'], ['content' => '乙第一条']);
        $c3 = $this->commentViaHttp($bob, $can['id'], ['content' => '乙第三条']);
        $p1 = $this->commentViaHttp($bob, $personaCan['id'], [
            'content' => '乙分身第一条',
            'identity_mode' => 'PERSONA',
            'persona_id' => $persona['id'],
        ]);
        $p2 = $this->commentViaHttp($bob, $personaCan['id'], [
            'content' => '乙分身回复第一条',
            'identity_mode' => 'PERSONA',
            'persona_id' => $persona['id'],
            'reply_to_id' => $p1['id'],
        ]);
        // 丙引用乙的 NORMAL 评论 c3
        $cr1 = $this->commentViaHttp($carol, $can['id'], [
            'content' => '丙回复乙第三条',
            'reply_to_id' => $c3['id'],
        ]);

        // 折叠 c1 / p1 后：折叠占位（正文 / 作者 null）仍在上下文，引用折叠目标出站归 null
        DB::table('comments')->whereIn('id', [$c1['id'], $p1['id']])->update(['status' => 2]);
        $folded = $this->getJsonData($alice, "/v1/cans/{$can['id']}/comments/{$c3['id']}/context?radius=5");
        $foldedById = array_column($folded['items'], null, 'id');
        $this->assertSame(2, $foldedById[$c1['id']]['status']);
        $this->assertNull($foldedById[$c1['id']]['content']);
        $this->assertNull($foldedById[$c1['id']]['author']);
        $this->assertSame($c3['id'], $foldedById[$cr1['id']]['reply_to_id']);
        $personaFolded = $this->getJsonData($alice, "/v1/cans/{$personaCan['id']}/comments/{$p2['id']}/context?radius=5");
        $personaFoldedById = array_column($personaFolded['items'], null, 'id');
        $this->assertNull($personaFoldedById[$p2['id']]['reply_to_id'], '引用目标折叠后出站归 null');

        // 甲拉黑乙：乙锚点 404；丙的评论仍可见但其对乙评论的引用出站归 null，乙的周边评论整页排除
        $block = $this->blocks->blockUsersInternal($alice['id'], $bob['id'], 'USER', '测试用户');
        $resp = $this->getRaw($alice, "/v1/cans/{$can['id']}/comments/{$c3['id']}/context?radius=5");
        $this->assertSame(404, $resp->status(), '拉黑作者锚点统一 404');
        $afterBlock = $this->getJsonData($alice, "/v1/cans/{$can['id']}/comments/{$cr1['id']}/context?radius=5");
        $afterBlockById = array_column($afterBlock['items'], null, 'id');
        $this->assertArrayNotHasKey($c3['id'], $afterBlockById, '拉黑作者的周边评论被排除');
        $this->assertNull($afterBlockById[$cr1['id']]['reply_to_id'], '引用作者被拉黑后出站归 null');
        $this->blocks->unblock($alice['id'], (string) $block['id']);

        // 解除后恢复：c3 引用恢复可见（c1 / p1 仍折叠）
        $restored = $this->getJsonData($alice, "/v1/cans/{$can['id']}/comments/{$cr1['id']}/context?radius=5");
        $restoredById = array_column($restored['items'], null, 'id');
        $this->assertSame($c3['id'], $restoredById[$cr1['id']]['reply_to_id']);

        // 分身软删后历史评论保留原资料展示（scoped_token 同罐稳定）
        $this->personas->delete($bob['id'], $persona['id']);
        $afterPersonaDelete = $this->getJsonData($alice, "/v1/cans/{$personaCan['id']}/comments/{$p2['id']}/context?radius=5");
        $personaById = array_column($afterPersonaDelete['items'], null, 'id');
        $this->assertSame('浪里白条', $personaById[$p2['id']]['author']['display_name'], '分身软删保留历史展示');
        $this->assertSame($this->expectedScopedToken($personaCan['id'], $bob['id']), $personaById[$p2['id']]['author']['scoped_token']);

        // 账号注销后按「已注销用户」渲染（user_id 绝不出站）
        $dave = $this->makeCanUser('ctx-render-dave');
        $daveComment = $this->commentViaHttp($dave, $can['id'], ['content' => '丁的评论']);
        $daveSid = $this->sidOf($dave['session']);
        $daveTicket = $this->reauthTicket($dave['session'], 'wechat', 'ctx-render-dave', TicketStore::ACTION_DELETE);
        $this->account->delete($dave['id'], $daveSid, $daveTicket);
        $this->expireDeletionPeriod();
        $afterDeletion = $this->getJsonData($alice, "/v1/cans/{$can['id']}/comments/{$c3['id']}/context?radius=5");
        $deletionById = array_column($afterDeletion['items'], null, 'id');
        $this->assertSame('已注销用户', $deletionById[$daveComment['id']]['author']['display_name']);
        $this->assertNull($deletionById[$daveComment['id']]['author']['user_id']);
    }

    public function testCursorDomainRejectsLegacyCrossDirectionAndCrossCanCursors(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('ctx-cur-alice');
        $bob = $this->makeCanUser('ctx-cur-bob');
        $can = $this->createCanViaHttp($alice);
        $otherCan = $this->createCanViaHttp($alice);
        $ids = $this->seedCommentsAt($alice['id'], $can['id'], 5);

        // ids[3] 的 older 游标与 ids[1] 的 newer 游标（各侧均有探测行，游标非 null）
        $olderContext = $this->getJsonData($bob, "/v1/cans/{$can['id']}/comments/{$ids[3]}/context?radius=1");
        $olderCursor = (string) $olderContext['older_cursor'];
        $this->assertNotNull($olderContext['older_cursor']);
        $newerContext = $this->getJsonData($bob, "/v1/cans/{$can['id']}/comments/{$ids[1]}/context?radius=1");
        $newerCursor = (string) $newerContext['newer_cursor'];
        $this->assertNotNull($newerContext['newer_cursor']);

        // 原单罐列表游标 / 跨方向 / 跨罐 / 损坏 / 缺域一律 400
        $legacyCursor = (string) $this->getJsonData($bob, "/v1/cans/{$can['id']}/comments?limit=1")['next_cursor'];
        $rejected = [
            "/v1/cans/{$can['id']}/comments/context-page?direction=older&cursor=" . urlencode($legacyCursor),
            "/v1/cans/{$can['id']}/comments/context-page?direction=newer&cursor=" . urlencode($olderCursor),
            "/v1/cans/{$can['id']}/comments/context-page?direction=older&cursor=" . urlencode($newerCursor),
            "/v1/cans/{$otherCan['id']}/comments/context-page?direction=older&cursor=" . urlencode($olderCursor),
            '/v1/cans/' . $can['id'] . '/comments?cursor=' . urlencode($olderCursor),
            '/v1/cans/' . $can['id'] . '/comments/context-page?direction=older&cursor=' . urlencode('broken-cursor'),
            '/v1/cans/' . $can['id'] . '/comments/context-page?direction=older&cursor=' . urlencode(KeysetCursor::encode('2026-12-14T08:00:00.000000+00:00', $ids[0])),
        ];
        foreach ($rejected as $path) {
            $resp = $this->getRaw($bob, $path);
            $this->assertSame(400, $resp->status(), "$path 应 400: " . $resp->rawBody());
            $this->assertSame(ErrorCode::INVALID_PARAM, $resp->json()['code']);
        }

        // 跨账号：甲重放乙的上下文游标 400
        $resp = $this->getRaw($alice, "/v1/cans/{$can['id']}/comments/context-page?direction=older&cursor=" . urlencode($olderCursor));
        $this->assertSame(400, $resp->status(), '跨账号上下文游标应 400');
        $this->assertSame(ErrorCode::INVALID_PARAM, $resp->json()['code']);

        // 同账号同方向复用合法
        $this->getJsonData($bob, "/v1/cans/{$can['id']}/comments/context-page?direction=older&limit=10&cursor=" . urlencode($olderCursor));
    }

    public function testQueryCountIsConstantRegardlessOfAnchorDepth(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('ctx-q-alice');
        $can = $this->createCanViaHttp($alice);
        $ids = $this->seedCommentsAt($alice['id'], $can['id'], 40);

        // 浅锚点与深锚点 SQL 次数一致（keyset 定位不随页深增长）；1 条与满页上下文一致（无 N+1）。
        // 上界构成：请求级鉴权 2 + 父罐 1 + 拉黑 1 + 锚点 1 + 前后侧各 1 + 渲染批量（参加者 + 作者）2 = 9
        $shallow = $this->measureGetQueries($alice, "/v1/cans/{$can['id']}/comments/{$ids[1]}/context?radius=1");
        $deep = $this->measureGetQueries($alice, "/v1/cans/{$can['id']}/comments/{$ids[38]}/context?radius=20");
        $this->assertSame($shallow, $deep, "浅层与深层定位 SQL 次数必须一致：浅=$shallow 深=$deep");
        $this->assertLessThanOrEqual(9, $deep, '定位 + 渲染总查询应有界');
    }

    /**
     * 以递增微秒时间戳为指定罐头批量造评论（作者 participant 先行写入满足复合外键）。
     *
     * @return list<string> 旧→新评论 id
     */
    private function seedCommentsAt(string $authorId, string $canId, int $count): array
    {
        // HTTP 发布的罐头已有楼主 participant；直插罐头（或重复调用）时补建，满足复合外键
        if (!DB::table('can_participants')->where('can_id', $canId)->where('user_id', $authorId)->exists()) {
            DB::table('can_participants')->insert([
                'can_id' => $canId,
                'user_id' => $authorId,
                'scoped_token' => substr(hash('sha256', "$canId:$authorId"), 0, 16),
                'identity_mode' => 'REAL',
            ]);
        }

        $ids = [];
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $id = UuidV7::generate();
            $ids[] = $id;
            $rows[] = [
                'id' => $id,
                'can_id' => $canId,
                'author_user_id' => $authorId,
                'reply_to_id' => null,
                'content' => "批量评论 $i",
                'status' => 1,
                'created_at' => sprintf('2026-12-10 09:00:00.%06d+00', $i),
            ];
        }
        DB::table('comments')->insert($rows);

        return $ids;
    }

    /** @throws Throwable */
    private function getRaw(array $user, string $path): HttpResponse
    {
        return $this->kernel()->request('GET', $path, [
            'token' => $user['token'],
            'remoteIp' => '198.18.99.7',
        ]);
    }

    /** @throws Throwable */
    private function getJsonData(array $user, string $path, int $expectStatus = 200): array
    {
        $response = $this->getRaw($user, $path);
        $this->assertSame($expectStatus, $response->status(), "$path: " . $response->rawBody());

        return $response->json()['data'];
    }

    /** @throws Throwable */
    private function commentViaHttp(array $user, string $canId, array $overrides = [], int $expectStatus = 201): array
    {
        return $this->postJson($user, "/v1/cans/$canId/comments", array_merge([
            'content' => '测试评论',
            'identity_mode' => 'REAL',
        ], $overrides), $expectStatus);
    }

    /** @throws Throwable */
    private function deleteCanViaHttp(array $user, string $canId, int $expectStatus = 204): void
    {
        $response = $this->kernel()->request('DELETE', "/v1/cans/$canId", [
            'token' => $user['token'],
            'remoteIp' => '198.18.99.7',
        ]);
        $this->assertSame($expectStatus, $response->status(), $response->rawBody());
    }

    private function measureGetQueries(array $user, string $path): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->getJsonData($user, $path);

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}
