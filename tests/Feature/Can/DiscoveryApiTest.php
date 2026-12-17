<?php

declare(strict_types=1);

namespace tests\Feature\Can;

use app\Modules\Can\Service\DiscoveryService;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use app\exception\ErrorCode;
use app\support\KeysetCursor;
use app\support\UuidV7;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use tests\Support\HttpResponse;
use tests\Support\IdentityTestApp;
use Throwable;

/**
 * 跨海发现流（M8）完整集成契约（真实 PostgreSQL + Redis + HttpKernel 路由 / 中间件 / 控制器栈）：
 * - 鉴权、严格查询参数白名单、mode / sea_id / limit / cursor 入参边界与空配置行为；
 * - 配置白名单：允许海跨海聚合、排除海与带 warning_banner 海强制排除、单海限定统一 404；
 * - 可见性矩阵：已删 / 私密 / 暗隐藏 / 本人公开 / 本人暗隐藏全部排除、双向拉黑库侧过滤、
 *   连续不可见记录不产生假空页；
 * - 同微秒多海排序与游标翻页、跨域 / 跨海范围 / 跨模式 / 跨账号游标拒绝；
 * - 等回应口径：关评排除、首个他人评论退出、作者自评退出、折叠归零重新进入；
 * - 只读零副作用（seen、池分值、评论计数、通知已读不变）与原海列表 / 捞罐回归。
 */
final class DiscoveryApiTest extends CanTestCase
{
    /** 测试内是否重绑过 DiscoveryService（tearDown 恢复生产装配） */
    private bool $discoveryRebound = false;

    protected function tearDown(): void
    {
        if ($this->discoveryRebound) {
            Container::getInstance()->forgetInstance(DiscoveryService::class);
            $this->discoveryRebound = false;
        }
        parent::tearDown();
    }

    /** 以指定白名单重绑 DiscoveryService（config 白名单是生产固定配置，测试经容器实例替换） */
    private function useDiscoveryWhitelist(array $seaIds): void
    {
        $container = Container::getInstance();
        $container->instance(DiscoveryService::class, new DiscoveryService(
            $container->get(IdentityFacadeInterface::class),
            $container->get(SafetyFacadeInterface::class),
            $seaIds,
        ));
        $this->discoveryRebound = true;
    }

    public function testAuthBoundaryParamWhitelistAndEmptyConfigBehavior(): void
    {
        // 显式注入空白名单，避免未来运营在 config/can.php 开放海后误触发 CI 失败
        $this->useDiscoveryWhitelist([]);
        $this->makeSea(1);
        $alice = $this->makeCanUser('dsc-auth-alice');
        $bob = $this->makeCanUser('dsc-auth-bob');

        // 1) 未登录 401
        $resp = $this->kernel()->request('GET', '/v1/discovery/cans?mode=latest');
        $this->assertSame(401, $resp->status(), '未登录访问发现流应 401');

        // 2) 默认空白名单：聚合空页 200（不聚合、绝不放开全部海）；带 sea_id 统一 404
        foreach ([['mode=latest'], ['mode=unanswered'], ['mode=latest&limit=1'], ['mode=latest&cursor=']] as $query) {
            $data = $this->getJsonData($alice, '/v1/discovery/cans?' . $query[0]);
            $this->assertSame(['items' => [], 'next_cursor' => null], $data, "空白名单应空页: {$query[0]}");
        }
        foreach ([1, 999] as $seaId) {
            $resp = $this->getRaw($alice, "/v1/discovery/cans?mode=latest&sea_id=$seaId");
            $this->assertSame(404, $resp->status(), "空白名单带 sea_id=$seaId 应 404");
            $this->assertSame(ErrorCode::NOT_FOUND, $resp->json()['code']);
        }

        // 空白名单下损坏 / 缺域 / 跨接口游标同样 400（游标校验先于聚合范围判定，不因空页误返 200）
        $corruptCursorQueries = [
            '/v1/discovery/cans?mode=latest&cursor=broken-cursor',
            '/v1/discovery/cans?mode=unanswered&cursor=' . urlencode('not-valid-base64!!!'),
            '/v1/discovery/cans?mode=latest&cursor=' . urlencode(KeysetCursor::encode('2026-12-14T08:00:00.000000+00:00', UuidV7::generate())),
            '/v1/discovery/cans?mode=latest&cursor=' . urlencode(KeysetCursor::encode('2026-12-14T08:00:00.000000+00:00', UuidV7::generate(), 'discovery:latest:all:' . substr(hash('sha256', strtolower($bob['id'])), 0, 16))),
        ];
        foreach ($corruptCursorQueries as $path) {
            $resp = $this->getRaw($alice, $path);
            $this->assertSame(400, $resp->status(), "$path 空白名单下非法游标应 400: " . $resp->rawBody());
            $this->assertSame(ErrorCode::INVALID_PARAM, $resp->json()['code']);
        }

        // 3) 参数白名单与边界：未知参数 / 非法 mode / sea_id 越界 / limit 越界一律 400
        $aliceCan = $this->createCanViaHttp($alice);
        $badQueries = [
            'sea_id=1',
            'user_id=' . $bob['id'],
            'author_user_id=' . $bob['id'],
            'sort=created_at',
            'order=asc',
            'offset=5',
            'mode',
            'mode=',
            'mode=hot',
            'mode=LATEST',
            'mode[]=latest',
            'mode=latest&sea_id=abc',
            'mode=latest&sea_id=0',
            'mode=latest&sea_id=-1',
            'mode=latest&sea_id=32768',
            'mode=latest&sea_id=1.5',
            'mode=latest&sea_id[]=1',
            'mode=latest&limit=0',
            'mode=latest&limit=-1',
            'mode=latest&limit=51',
            'mode=latest&limit=abc',
            'mode=latest&limit=1.5',
            'mode=latest&limit=',
            'mode=latest&limit[]=10',
            'mode=latest&cursor[]=abc',
        ];
        foreach ($badQueries as $query) {
            $resp = $this->getRaw($alice, "/v1/discovery/cans?$query");
            $this->assertSame(400, $resp->status(), "/v1/discovery/cans?$query 应 400: " . $resp->rawBody());
            $this->assertSame(ErrorCode::INVALID_PARAM, $resp->json()['code']);
        }

        // 4) limit 边界内合法（1 / 50）与空游标按缺省处理（空白名单下不带 sea_id，聚合为空仍 200）
        $this->getJsonData($alice, '/v1/discovery/cans?mode=latest&limit=1');
        $this->getJsonData($alice, '/v1/discovery/cans?mode=latest&limit=50');
        $this->getJsonData($alice, '/v1/discovery/cans?mode=latest&cursor=');

        // 5) 旧三条接口行为不变：原海列表仍按 sea_id 必填返回本人内容，捞罐仍可返回 null
        $seaList = $this->getJsonData($alice, '/v1/cans?sea_id=1');
        $this->assertCount(1, $seaList['items'], '原海列表行为不变（本人可见自己的罐）');
        $pick = $this->postJson($bob, '/v1/cans/pick', ['sea_id' => 1], 200);
        $this->assertArrayHasKey('item', $pick, '捞罐接口行为不变');
    }

    public function testWhitelistAggregatesAllowedSeasAndForceExcludesWarningBannerSeas(): void
    {
        $this->makeSea(1);
        $this->makeSea(2);
        $this->makeSea(3);
        $this->makeSea(4, ['warning_banner' => '预警海：内容可能引起不适']);
        // 海 3 正常存在但不在白名单（未开放）；预警海 4 故意配置进白名单：生效集合必须只剩 1、2
        // （预警海由服务层强制排除，即使运营配置错误也不会跨海露出）
        $this->useDiscoveryWhitelist([1, 2, 4]);

        $alice = $this->makeCanUser('dsc-wl-alice');
        $bob = $this->makeCanUser('dsc-wl-bob');
        $bobCan1 = $this->createCanViaHttp($bob, ['sea_id' => 1, 'content' => '乙在海1']);
        $bobCan2 = $this->createCanViaHttp($bob, ['sea_id' => 2, 'content' => '乙在海2']);
        $bobCan3 = $this->createCanViaHttp($bob, ['sea_id' => 3, 'content' => '乙在排除海3']);
        $bobCan4 = $this->createCanViaHttp($bob, ['sea_id' => 4, 'content' => '乙在预警海4']);

        // 跨海聚合只含允许海 1、2（新→旧），排除海与预警海不出现
        $latest = $this->getJsonData($alice, '/v1/discovery/cans?mode=latest');
        $this->assertSame([$bobCan2['id'], $bobCan1['id']], array_column($latest['items'], 'id'));
        $this->assertSame([2, 1], array_column($latest['items'], 'sea_id'));

        // 单海限定：允许海正常返回；排除海 / 预警海 / 未知海统一 404 不区分原因
        $sea1Only = $this->getJsonData($alice, '/v1/discovery/cans?mode=latest&sea_id=1');
        $this->assertSame([$bobCan1['id']], array_column($sea1Only['items'], 'id'));
        foreach ([3, 4, 999] as $seaId) {
            $resp = $this->getRaw($alice, "/v1/discovery/cans?mode=latest&sea_id=$seaId");
            $this->assertSame(404, $resp->status(), "sea_id=$seaId 应统一 404");
            $this->assertSame(ErrorCode::NOT_FOUND, $resp->json()['code']);
        }

        // unanswered 模式同样聚合允许海
        $unanswered = $this->getJsonData($alice, '/v1/discovery/cans?mode=unanswered');
        $this->assertSame([$bobCan2['id'], $bobCan1['id']], array_column($unanswered['items'], 'id'));
    }

    public function testVisibilityMatrixOwnCansAndStateTransitionsAreExcluded(): void
    {
        $this->makeSea(1);
        $this->useDiscoveryWhitelist([1]);

        $alice = $this->makeCanUser('dsc-vis-alice');
        $bob = $this->makeCanUser('dsc-vis-bob');

        // Alice 的公开 / 私密 / 暗隐藏罐
        $alicePublic = $this->createCanViaHttp($alice, ['content' => '甲公开罐']);
        $alicePrivate = $this->createCanViaHttp($alice, ['content' => '甲私密罐', 'visibility' => 'PRIVATE']);
        $aliceShadow = $this->createCanViaHttp($alice, ['content' => '甲暗隐藏罐']);
        $this->setVisibility($aliceShadow['id'], 'SHADOW_HIDDEN');
        // Bob 自己的公开 / 私密 / 暗隐藏罐
        $bobPublic = $this->createCanViaHttp($bob, ['content' => '乙公开罐']);
        $bobPrivate = $this->createCanViaHttp($bob, ['content' => '乙私密罐', 'visibility' => 'PRIVATE']);
        $bobShadow = $this->createCanViaHttp($bob, ['content' => '乙暗隐藏罐']);
        $this->setVisibility($bobShadow['id'], 'SHADOW_HIDDEN');
        // 第三人的罐随后软删除
        $carol = $this->makeCanUser('dsc-vis-carol');
        $carolDeleted = $this->createCanViaHttp($carol, ['content' => '丙将删除的罐']);
        $carolPublic = $this->createCanViaHttp($carol, ['content' => '丙公开罐']);
        $this->deleteCanViaHttp($carol, $carolDeleted['id']);

        // 以乙（Bob）为读者：他人只看到公开罐，本人罐全排除（含本人公开，防止推断本人暗隐藏状态）
        $ids = array_column($this->getJsonData($bob, '/v1/discovery/cans?mode=latest')['items'], 'id');
        $this->assertSame([$carolPublic['id'], $alicePublic['id']], $ids);

        // 以丙为读者同样只看到他人公开罐
        $idsFromCarol = array_column($this->getJsonData($carol, '/v1/discovery/cans?mode=latest')['items'], 'id');
        $this->assertSame([$bobPublic['id'], $alicePublic['id']], $idsFromCarol);

        // 暗隐藏罐主本人也不经发现流看到：甲看不到自己的暗隐藏罐（统一排除本人全部罐）
        $idsFromAlice = array_column($this->getJsonData($alice, '/v1/discovery/cans?mode=latest')['items'], 'id');
        $this->assertSame([$carolPublic['id'], $bobPublic['id']], $idsFromAlice);
        $this->assertNotContains($aliceShadow['id'], $idsFromAlice);
    }

    public function testMutualBlockFilteredBeforePaginationAndNoFakeEmptyPages(): void
    {
        $this->makeSea(1);
        $this->useDiscoveryWhitelist([1]);

        $alice = $this->makeCanUser('dsc-blk-alice');
        $bob = $this->makeCanUser('dsc-blk-bob');
        $mallory = $this->makeCanUser('dsc-blk-mallory');
        // 乙与丙互拉黑（乙拉黑丙，稍后丙也拉黑乙），甲是无关第三人
        $blockAB = $this->blocks->blockUsersInternal($bob['id'], $mallory['id'], 'USER', '测试用户');

        // 交替造罐：可见(甲) 不可见(丙) 可见(甲) 不可见(丙) 可见(甲)，拉黑过滤必须在 limit+1 前完成
        $v1 = $this->createCanViaHttp($alice, ['content' => '可见一']);
        $i1 = $this->createCanViaHttp($mallory, ['content' => '拉黑一']);
        $v2 = $this->createCanViaHttp($alice, ['content' => '可见二']);
        $i2 = $this->createCanViaHttp($mallory, ['content' => '拉黑二']);
        $v3 = $this->createCanViaHttp($alice, ['content' => '可见三']);
        $i3 = $this->createCanViaHttp($mallory, ['content' => '拉黑三']);
        $v4 = $this->createCanViaHttp($alice, ['content' => '可见四']);

        // limit=2 首页恰好两条可见罐（无假空页），翻页到尽头无重复遗漏
        $page1 = $this->getJsonData($bob, '/v1/discovery/cans?mode=latest&limit=2');
        $this->assertSame([$v4['id'], $v3['id']], array_column($page1['items'], 'id'));
        $this->assertNotNull($page1['next_cursor']);

        $page2 = $this->getJsonData($bob, '/v1/discovery/cans?mode=latest&limit=2&cursor=' . urlencode((string) $page1['next_cursor']));
        $this->assertSame([$v2['id'], $v1['id']], array_column($page2['items'], 'id'));
        $this->assertNull($page2['next_cursor']);

        // limit=1 逐页翻完同样无假空页（连续不可见记录被库侧过滤）
        $seen = [];
        $cursor = null;
        do {
            $path = '/v1/discovery/cans?mode=latest&limit=1' . ($cursor !== null ? '&cursor=' . urlencode($cursor) : '');
            $page = $this->getJsonData($bob, $path);
            $seen = [...$seen, ...array_column($page['items'], 'id')];
            $cursor = $page['next_cursor'];
        } while ($cursor !== null);
        $this->assertSame([$v4['id'], $v3['id'], $v2['id'], $v1['id']], $seen);

        // 作者反向拉黑（丙拉黑乙）同样全量隔离；双向解除后恢复可见
        $blockBA = $this->blocks->blockUsersInternal($mallory['id'], $bob['id'], 'USER', '测试用户');
        $idsAfterBlock = array_column($this->getJsonData($bob, '/v1/discovery/cans?mode=latest&limit=50')['items'], 'id');
        $this->assertNotContains($i1['id'], $idsAfterBlock);
        $this->blocks->unblock($mallory['id'], (string) $blockBA['id']);
        $this->blocks->unblock($bob['id'], (string) $blockAB['id']);
        $idsAfterUnblock = array_column($this->getJsonData($bob, '/v1/discovery/cans?mode=latest&limit=50')['items'], 'id');
        $this->assertContains($i1['id'], $idsAfterUnblock);
    }

    public function testSameMicrosecondOrderingAcrossSeasAndCursorPagination(): void
    {
        $this->makeSea(1);
        $this->makeSea(2);
        $this->useDiscoveryWhitelist([1, 2]);

        $alice = $this->makeCanUser('dsc-ts-alice');
        $author = $this->makeCanUser('dsc-ts-author');

        // 同一微秒跨海四条：UUIDv7 同毫秒内随机段无序，先生成再按字节序分配，排序必须由
        // (created_at DESC, id DESC) 双列裁决（PG uuid 比较与 hex 字节序一致）
        $sameTs = '2026-12-10 08:00:00.123456+00';
        $generated = [UuidV7::generate(), UuidV7::generate(), UuidV7::generate(), UuidV7::generate()];
        sort($generated);
        $t1 = $this->insertCanAt($author['id'], 1, $sameTs, ['content' => '同微秒海1-A', 'id' => $generated[0]]);
        $t2 = $this->insertCanAt($author['id'], 2, $sameTs, ['content' => '同微秒海2-B', 'id' => $generated[1]]);
        $t3 = $this->insertCanAt($author['id'], 1, $sameTs, ['content' => '同微秒海1-C', 'id' => $generated[2]]);
        $t4 = $this->insertCanAt($author['id'], 2, $sameTs, ['content' => '同微秒海2-D', 'id' => $generated[3]]);
        // 另有更早与更晚的锚定罐
        $older = $this->insertCanAt($author['id'], 1, '2026-12-10 07:59:59.000000+00', ['content' => '更早']);
        $newer = $this->insertCanAt($author['id'], 1, '2026-12-10 08:00:01.000000+00', ['content' => '更晚']);

        $ids = array_column($this->getJsonData($alice, '/v1/discovery/cans?mode=latest&limit=50')['items'], 'id');
        $this->assertSame([$newer, $t4, $t3, $t2, $t1, $older], $ids, '同微秒按 id DESC 稳定排序');

        // limit=2 翻页结果与全集一致（无重复遗漏）
        $seen = [];
        $cursor = null;
        do {
            $path = '/v1/discovery/cans?mode=latest&limit=2' . ($cursor !== null ? '&cursor=' . urlencode($cursor) : '');
            $page = $this->getJsonData($alice, $path);
            $seen = [...$seen, ...array_column($page['items'], 'id')];
            $cursor = $page['next_cursor'];
        } while ($cursor !== null);
        $this->assertSame($ids, $seen);

        // 游标载荷不携带明文账号
        $firstCursor = (string) $this->getJsonData($alice, '/v1/discovery/cans?mode=latest&limit=1')['next_cursor'];
        $decoded = base64_decode(strtr($firstCursor, '-_', '+/'), true);
        $this->assertIsString($decoded);
        $this->assertStringNotContainsString(strtolower($alice['id']), strtolower($decoded));
    }

    public function testCursorDomainBindingRejectsCrossScopeAndCrossAccountReuse(): void
    {
        $this->makeSea(1);
        $this->makeSea(2);
        $this->useDiscoveryWhitelist([1, 2]);

        $alice = $this->makeCanUser('dsc-cur-alice');
        $bob = $this->makeCanUser('dsc-cur-bob');
        $this->createCanViaHttp($bob, ['sea_id' => 1, 'content' => '海1旧罐']);
        $this->createCanViaHttp($bob, ['sea_id' => 1, 'content' => '海1新罐']);
        $this->createCanViaHttp($bob, ['sea_id' => 2, 'content' => '海2旧罐']);
        $this->createCanViaHttp($bob, ['sea_id' => 2, 'content' => '海2新罐']);
        // 甲自有两罐：供 /v1/me/cans 造出可用游标（本人内容不进发现流，互不干扰）
        $this->createCanViaHttp($alice, ['content' => '甲罐一']);
        $this->createCanViaHttp($alice, ['content' => '甲罐二']);

        // 直接对原始响应字段断言（先强转再 notNull 会制造永真断言）
        $all = $this->getJsonData($alice, '/v1/discovery/cans?mode=latest&limit=1');
        $sea1 = $this->getJsonData($alice, '/v1/discovery/cans?mode=latest&sea_id=1&limit=1');
        $sea2 = $this->getJsonData($alice, '/v1/discovery/cans?mode=latest&sea_id=2&limit=1');
        $unanswered = $this->getJsonData($alice, '/v1/discovery/cans?mode=unanswered&limit=1');
        $seaList = $this->getJsonData($alice, '/v1/cans?sea_id=1&limit=1');
        $myCans = $this->getJsonData($alice, '/v1/me/cans?limit=1');
        foreach ([$all, $sea1, $sea2, $unanswered, $seaList, $myCans] as $page) {
            $this->assertIsString($page['next_cursor'], '本用例各列表首屏必须产出翻页游标');
        }

        // 同账号（甲）跨模式 / 跨海范围 / 双向跨接口 / 损坏缺域游标全部 400
        $sameAccountRejections = [
            // 跨模式：latest ↔ unanswered 双向
            "/v1/discovery/cans?mode=unanswered&cursor=" . urlencode($all['next_cursor']),
            "/v1/discovery/cans?mode=latest&cursor=" . urlencode($unanswered['next_cursor']),
            // 跨海范围：all ↔ sea:1 ↔ sea:2
            "/v1/discovery/cans?mode=latest&sea_id=1&cursor=" . urlencode($all['next_cursor']),
            "/v1/discovery/cans?mode=latest&cursor=" . urlencode($sea1['next_cursor']),
            "/v1/discovery/cans?mode=latest&sea_id=2&cursor=" . urlencode($sea1['next_cursor']),
            "/v1/discovery/cans?mode=latest&cursor=" . urlencode($sea2['next_cursor']),
            "/v1/discovery/cans?mode=unanswered&sea_id=1&cursor=" . urlencode($unanswered['next_cursor']),
            // 发现游标 → 原海列表 / 我的罐头
            '/v1/cans?sea_id=1&cursor=' . urlencode($all['next_cursor']),
            '/v1/me/cans?cursor=' . urlencode($all['next_cursor']),
            // 原海列表 / 我的罐头游标 → 发现流
            '/v1/discovery/cans?mode=latest&cursor=' . urlencode($seaList['next_cursor']),
            '/v1/discovery/cans?mode=latest&cursor=' . urlencode($myCans['next_cursor']),
            // 损坏 / 缺域
            '/v1/discovery/cans?mode=latest&cursor=' . urlencode('not-valid-base64!!!'),
            '/v1/discovery/cans?mode=latest&cursor=' . urlencode(KeysetCursor::encode('2026-12-14T08:00:00.000000+00:00', UuidV7::generate())),
        ];
        foreach ($sameAccountRejections as $path) {
            $resp = $this->getRaw($alice, $path);
            $this->assertSame(400, $resp->status(), "$path 跨域游标应 400: " . $resp->rawBody());
            $this->assertSame(ErrorCode::INVALID_PARAM, $resp->json()['code']);
        }

        // 跨账号单独验证（乙复用甲游标），与跨域区分
        $resp = $this->getRaw($bob, '/v1/discovery/cans?mode=latest&cursor=' . urlencode($all['next_cursor']));
        $this->assertSame(400, $resp->status(), '跨账号游标应 400');
        $this->assertSame(ErrorCode::INVALID_PARAM, $resp->json()['code']);
    }

    public function testUnansweredModeLifecycleWithFoldZeroAndFirstCommentExit(): void
    {
        $this->makeSea(1);
        $this->useDiscoveryWhitelist([1]);

        $alice = $this->makeCanUser('dsc-un-alice');
        $bob = $this->makeCanUser('dsc-un-bob');

        $answered = $this->createCanViaHttp($bob, ['content' => '已回应罐']);
        $closed = $this->createCanViaHttp($bob, ['content' => '关评罐', 'allow_comment' => false]);
        $open = $this->createCanViaHttp($bob, ['content' => '待回应罐']);
        $selfCommented = $this->createCanViaHttp($bob, ['content' => '将被自评的罐']);

        // 甲先回应「已回应罐」，使其退出等回应（created 顺序：answered → closed → open → selfCommented，新→旧）
        $this->commentViaHttp($alice, $answered['id'], ['content' => '甲的既有回应']);
        $latestIds = array_column($this->getJsonData($alice, '/v1/discovery/cans?mode=latest&limit=50')['items'], 'id');
        $this->assertSame([$selfCommented['id'], $open['id'], $closed['id'], $answered['id']], $latestIds);
        // 等回应：关评罐排除，零回复罐在列（含即将被自评的罐）
        $unansweredIds = array_column($this->getJsonData($alice, '/v1/discovery/cans?mode=unanswered&limit=50')['items'], 'id');
        $this->assertSame([$selfCommented['id'], $open['id']], $unansweredIds);

        // 首个他人评论：立即退出等回应，仍在最新
        $comment = $this->commentViaHttp($alice, $open['id'], ['content' => '首条回应']);
        $unansweredIds = array_column($this->getJsonData($alice, '/v1/discovery/cans?mode=unanswered&limit=50')['items'], 'id');
        $this->assertNotContains($open['id'], $unansweredIds);
        $this->assertContains($open['id'], array_column($this->getJsonData($alice, '/v1/discovery/cans?mode=latest&limit=50')['items'], 'id'));

        // 作者自评同样计入 reply_count：自评后退出等回应（此时 open 已因甲评论退出，列表为空）
        $this->commentViaHttp($bob, $selfCommented['id'], ['content' => '楼主自评占位']);
        $unansweredIds = array_column($this->getJsonData($alice, '/v1/discovery/cans?mode=unanswered&limit=50')['items'], 'id');
        $this->assertSame([], $unansweredIds);

        // 折叠归零（仅剩 1 条 NORMAL 被折叠后 reply_count 回 0）：重新进入等回应
        DB::table('comments')->where('id', $comment['id'])->update(['status' => 2]);
        DB::table('cans')->where('id', $open['id'])->update(['reply_count' => 0]);
        $unansweredIds = array_column($this->getJsonData($alice, '/v1/discovery/cans?mode=unanswered&limit=50')['items'], 'id');
        $this->assertSame([$open['id']], $unansweredIds);
    }

    public function testRealAndPersonaMixedRenderingWithScopedTokenIsolation(): void
    {
        $this->makeSea(1);
        $this->makeSea(2);
        $this->useDiscoveryWhitelist([1, 2]);

        $alice = $this->makeCanUser('dsc-mix-alice');
        $bob = $this->makeCanUser('dsc-mix-bob');
        DB::table('users')->where('id', $bob['id'])->update(['is_guardian' => true]);
        $persona = $this->personas->create($bob['id'], '夜航星', 'av-3', '安心');

        // 匿名 / 真身混排：乙的真身公开罐（海 1，开守护）与两个分身罐（海 1 / 海 2）
        $realCan = $this->createCanViaHttp($bob, ['sea_id' => 1, 'content' => '乙真身罐', 'show_guardian' => true]);
        $personaCan1 = $this->createCanViaHttp($bob, ['sea_id' => 1, 'content' => '乙分身罐一', 'identity_mode' => 'PERSONA', 'persona_id' => $persona['id']]);
        $personaCan2 = $this->createCanViaHttp($bob, ['sea_id' => 2, 'content' => '乙分身罐二', 'identity_mode' => 'PERSONA', 'persona_id' => $persona['id']]);
        $this->likeViaHttp($alice, $realCan['id']);

        $latest = $this->getJsonData($alice, '/v1/discovery/cans?mode=latest&limit=50');
        $this->assertSame([$personaCan2['id'], $personaCan1['id'], $realCan['id']], array_column($latest['items'], 'id'));
        $byId = array_column($latest['items'], null, 'id');

        // 真身视图：REAL 白名单五字段（守护标识准确）
        $realView = $byId[$realCan['id']];
        $this->assertSame(['mode', 'user_id', 'display_name', 'avatar_url', 'is_guardian'], array_keys($realView['author']));
        $this->assertSame('REAL', $realView['author']['mode']);
        $this->assertTrue($realView['author']['is_guardian']);

        // 分身视图：六字段白名单，绝不携带底层 user_id / persona_id；乙是楼主 is_op=true
        foreach ([$personaCan1, $personaCan2] as $can) {
            $view = $byId[$can['id']];
            $this->assertSame(['mode', 'scoped_token', 'display_name', 'avatar_code', 'mood_tag', 'is_op'], array_keys($view['author']));
            $this->assertSame('PERSONA', $view['author']['mode']);
            $this->assertTrue($view['author']['is_op']);
            $encoded = json_encode($view, JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString($bob['id'], $encoded, '分身视图不得泄露底层 user_id');
            $this->assertStringNotContainsString($persona['id'], $encoded, '分身视图不得泄露 persona_id');
        }

        // 同作者同分身跨海跨罐 scoped_token 隔离（单帖身份唯一来源在 can_participants）
        $this->assertSame($this->expectedScopedToken($personaCan1['id'], $bob['id']), $byId[$personaCan1['id']]['author']['scoped_token']);
        $this->assertSame($this->expectedScopedToken($personaCan2['id'], $bob['id']), $byId[$personaCan2['id']]['author']['scoped_token']);
        $this->assertNotSame(
            $byId[$personaCan1['id']]['author']['scoped_token'],
            $byId[$personaCan2['id']]['author']['scoped_token'],
            '同分身在不同罐 scoped_token 必须隔离',
        );

        // liked_by_me 精确：甲共鸣过的罐 true，其余 false
        $this->assertTrue($byId[$realCan['id']]['liked_by_me']);
        $this->assertFalse($byId[$personaCan1['id']]['liked_by_me']);
        $this->assertFalse($byId[$personaCan2['id']]['liked_by_me']);
    }

    public function testCursorSurvivesWhitelistTighteningAndWarningBannerChange(): void
    {
        $this->makeSea(1);
        $this->makeSea(2);
        $this->useDiscoveryWhitelist([1, 2]);

        $alice = $this->makeCanUser('dsc-tighten-alice');
        $bob = $this->makeCanUser('dsc-tighten-bob');
        $sea1Can = $this->createCanViaHttp($bob, ['sea_id' => 1, 'content' => '海1罐']);
        $sea2Can = $this->createCanViaHttp($bob, ['sea_id' => 2, 'content' => '海2罐']);

        // 首页（跨海 all，limit=1）取得旧游标
        $page1 = $this->getJsonData($alice, '/v1/discovery/cans?mode=latest&limit=1');
        $this->assertIsString($page1['next_cursor']);

        // 白名单收紧（移除海 2）：游标不作鉴权仍可用，聚合按当前生效集合自动只剩海 1；sea_id=2 立即 404
        $this->useDiscoveryWhitelist([1]);
        $page2 = $this->getJsonData($alice, '/v1/discovery/cans?mode=latest&limit=1&cursor=' . urlencode($page1['next_cursor']));
        $this->assertSame([$sea1Can['id']], array_column($page2['items'], 'id'));
        $this->assertNull($page2['next_cursor']);
        $resp = $this->getRaw($alice, '/v1/discovery/cans?mode=latest&sea_id=2');
        $this->assertSame(404, $resp->status(), '收紧后 sea_id=2 应 404');
        $this->assertSame(ErrorCode::NOT_FOUND, $resp->json()['code']);

        // 恢复白名单后给海 2 挂预警：跨海流立即排除（服务层过滤不信任配置），sea_id=2 立即 404
        $this->useDiscoveryWhitelist([1, 2]);
        DB::table('seas')->where('id', 2)->update(['warning_banner' => '新挂预警']);
        $page3 = $this->getJsonData($alice, '/v1/discovery/cans?mode=latest&limit=1&cursor=' . urlencode($page1['next_cursor']));
        $this->assertSame([$sea1Can['id']], array_column($page3['items'], 'id'));
        $this->assertNull($page3['next_cursor']);
        $resp = $this->getRaw($alice, '/v1/discovery/cans?mode=latest&sea_id=2');
        $this->assertSame(404, $resp->status(), '挂预警后 sea_id=2 应 404');
        $this->assertSame(ErrorCode::NOT_FOUND, $resp->json()['code']);
    }

    public function testDiscoveryReadIsReadOnlyWithZeroStateSideEffects(): void
    {
        $this->makeSea(1);
        $this->useDiscoveryWhitelist([1]);

        $alice = $this->makeCanUser('dsc-ro-alice');
        $bob = $this->makeCanUser('dsc-ro-bob');
        $bobCan = $this->createCanViaHttp($bob, ['content' => '乙的罐头']);
        $bobCan2 = $this->createCanViaHttp($bob, ['content' => '乙的第二只罐头']);
        $this->commentViaHttp($alice, $bobCan['id'], ['content' => '甲的回应（生成乙的通知）']);

        $redis = IdentityTestApp::redis();
        $poolKey = 'sea:pool:1';
        $seenKey = 'user:seen:' . $alice['id'];
        $poolBefore = $redis->command('zRange', [$poolKey, 0, -1, true]);
        $seenBefore = $redis->command('sMembers', [$seenKey]);
        $replyBefore = (int) DB::table('cans')->where('id', $bobCan['id'])->value('reply_count');
        $unreadBefore = $this->getJsonData($bob, '/v1/notifications/unread-count');

        // 连续翻页多个模式（含真实游标翻页与渲染批查），全部保持只读
        $this->getJsonData($alice, '/v1/discovery/cans?mode=latest&limit=50');
        $this->getJsonData($alice, '/v1/discovery/cans?mode=unanswered&limit=50');
        $page1 = $this->getJsonData($alice, '/v1/discovery/cans?mode=latest&limit=1');
        $this->assertIsString($page1['next_cursor'], '两条罐头下首页必须产出翻页游标');
        $page2 = $this->getJsonData($alice, '/v1/discovery/cans?mode=latest&limit=1&cursor=' . urlencode($page1['next_cursor']));
        $this->assertSame([$bobCan['id']], array_column($page2['items'], 'id'));
        $this->assertNull($page2['next_cursor']);

        $this->assertSame($poolBefore, $redis->command('zRange', [$poolKey, 0, -1, true]), '池分值不得变化');
        $this->assertSame($seenBefore, $redis->command('sMembers', [$seenKey]), 'seen 集合不得变化');
        $this->assertSame($replyBefore, (int) DB::table('cans')->where('id', $bobCan['id'])->value('reply_count'), '评论计数不得变化');
        $this->assertSame($unreadBefore, $this->getJsonData($bob, '/v1/notifications/unread-count'), '通知已读状态不得变化');
    }

    public function testQueryCountIsConstantBetweenOneAndTwentyItems(): void
    {
        $this->makeSea(1);
        $this->useDiscoveryWhitelist([1]);

        $alice = $this->makeCanUser('dsc-n1-alice');
        $author = $this->makeCanUser('dsc-n1-author');
        $this->insertCanAt($author['id'], 1, '2026-12-10 08:00:00.000000+00', ['content' => '单条']);
        $queriesWith1 = $this->measureGetQueries($alice, '/v1/discovery/cans?mode=latest&limit=1');

        for ($i = 0; $i < 20; $i++) {
            $this->insertCanAt($author['id'], 1, sprintf('2026-12-10 08:01:%02d.000000+00', $i), ['content' => "批量罐 $i"]);
        }
        $queriesWith20 = $this->measureGetQueries($alice, '/v1/discovery/cans?mode=latest&limit=20');

        $this->assertSame($queriesWith1, $queriesWith20, "1 条与 20 条 SQL 次数必须一致（无 N+1）：1 条=$queriesWith1, 20 条=$queriesWith20");
        $this->assertLessThanOrEqual(8, $queriesWith20, '发现首屏查询次数应有界');
    }

    /**
     * 固定 created_at 直插罐头（含楼主 participant；身份唯一来源缺失会让渲染 fail closed）。
     *
     * @param array<string, mixed> $overrides
     */
    private function insertCanAt(string $authorId, int $seaId, string $createdAt, array $overrides = []): string
    {
        $row = array_merge([
            'id' => UuidV7::generate(),
            'sea_id' => $seaId,
            'author_user_id' => $authorId,
            'content' => '固定时间罐头',
            'visibility' => 'PUBLIC',
            'allow_comment' => true,
            'reply_count' => 0,
            'like_count' => 0,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ], $overrides);
        DB::table('cans')->insert($row);
        DB::table('can_participants')->insert([
            'can_id' => $row['id'],
            'user_id' => $authorId,
            'scoped_token' => substr(hash('sha256', "{$row['id']}:$authorId"), 0, 16),
            'identity_mode' => 'REAL',
        ]);

        return (string) $row['id'];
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
    private function likeViaHttp(array $user, string $canId): void
    {
        $response = $this->kernel()->request('POST', "/v1/cans/$canId/like", [
            'token' => $user['token'],
            'remoteIp' => '198.18.99.7',
        ]);
        $this->assertSame(204, $response->status(), $response->rawBody());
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
