<?php

declare(strict_types=1);

namespace tests\Feature\Can;

use app\Modules\Can\Service\CanModerationHandler;
use app\Modules\Safety\Service\BlockService;
use app\Modules\Safety\Service\ReportService;
use app\Modules\Safety\Service\TargetRegistry;
use app\support\UuidV7;
use Illuminate\Support\Facades\DB;
use support\Container;

/**
 * CAN 载体接真实 Safety 链路（生产装配的 TargetRegistry）：
 * 解析复用罐头可见性（不可见 404）、固定脱敏标签；达阈值自动处置 PUBLIC → SHADOW_HIDDEN。
 */
final class CanReportTest extends CanTestCase
{
    private ReportService $reports;

    protected function setUp(): void
    {
        parent::setUp();
        // 生产装配的 TargetRegistry 已注册真实 CAN 解析器与处置器（惰性解析 CanService）
        $this->reports = new ReportService(
            Container::get(TargetRegistry::class),
            $this->facade,
            (int) config('safety.auto_moderation_threshold'),
        );
    }

    public function testReportResolvesVisibleCanWithFixedLabelAndWritesTargetUser(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $canId = $this->createCanViaHttp($alice)['id'];

        // 举报可见罐头：反查到真实作者，落库 target_user_id
        $result = $this->reports->submit($bob['id'], 'CAN', $canId, 'YP');
        $this->assertSame(1, $result['status']);
        $row = DB::table('reports')->where('target_id', $canId)->first();
        $this->assertSame($alice['id'], $row->target_user_id);

        // 穿透拉黑同一罐头：固定脱敏标签「一条罐头」，不携带内容或作者信息
        $blocks = new BlockService(Container::get(TargetRegistry::class));
        $blockView = $blocks->blockByTarget($bob['id'], 'CAN', $canId);
        $this->assertSame(['id', 'source_type', 'display_label', 'created_at'], array_keys($blockView));
        $this->assertSame('CAN', $blockView['source_type']);
        $this->assertSame('一条罐头', $blockView['display_label']);

        // 大写载体 ID 与小写等价（归一化贯穿解析与落库）
        $second = $this->makeCanUser();
        $result = $this->reports->submit($second['id'], 'CAN', strtoupper($canId), 'AD');
        $this->assertSame(1, $result['status']);
        $this->assertSame($canId, $result['target_id'], '响应 target_id 归一化为小写');
    }

    public function testInvisibleCanCannotBeResolvedOrReported(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $kernel = $this->kernel();

        $private = $this->createCanViaHttp($alice, ['visibility' => 'PRIVATE'])['id'];
        $gone = $this->createCanViaHttp($alice)['id'];
        $this->setVisibility($gone, 'DELETED');

        // 他人视角不可见：解析返回 null → 统一 404（不区分 PRIVATE / 已删除 / 不存在）
        foreach ([$private, $gone, UuidV7::generate()] as $targetId) {
            $response = $kernel->request('POST', '/v1/reports', [
                'token' => $bob['token'], 'remoteIp' => '198.18.99.7',
                'json' => ['target_type' => 'CAN', 'target_id' => $targetId, 'reason' => 'YP'],
            ]);
            $this->assertSame(404, $response->status(), (string) $targetId);
        }
        $this->assertSame(0, (int) DB::table('reports')->count());
    }

    public function testBlockedAuthorCanCannotBeResolved(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $canId = $this->createCanViaHttp($alice)['id'];
        $this->blocks->blockUsersInternal($bob['id'], $alice['id'], 'CAN', '一条罐头');

        // 双向拉黑后 PUBLIC 罐头对 bob 不可见：举报统一 404
        $this->assertBusinessError(
            fn () => $this->reports->submit($bob['id'], 'CAN', $canId, 'YP'),
            10004, 404, '拉黑作者后罐头不可解析',
        );
        $this->assertSame(0, (int) DB::table('reports')->count());
    }

    public function testThresholdModerationShadowHidesOnlyPublicAndKeepsAuthorView(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $reporter = $this->makeCanUser(trustScore: 100);
        $publicCan = $this->createCanViaHttp($alice)['id'];
        $privateCan = $this->createCanViaHttp($alice, ['visibility' => 'PRIVATE'])['id'];

        // PUBLIC 罐头达阈值：处置器在同一举报事务内 PUBLIC → SHADOW_HIDDEN，举报全部结案
        $result = $this->reports->submit($reporter['id'], 'CAN', $publicCan, 'YP');
        $this->assertSame(2, $result['status'], '权重 100 直接达阈值并结案');
        $this->assertSame('SHADOW_HIDDEN', DB::table('cans')->where('id', $publicCan)->value('visibility'));

        // 作者自己仍可见（出站映射 PUBLIC）；他人 404
        $kernel = $this->kernel();
        $own = $kernel->request('GET', "/v1/cans/$publicCan", ['token' => $alice['token']]);
        $this->assertSame(200, $own->status());
        $this->assertSame('PUBLIC', $own->json()['data']['visibility'], '不向任何人泄露暗隐藏状态');
        $stranger = $this->makeCanUser();
        $this->assertSame(404, $kernel->request('GET', "/v1/cans/$publicCan", ['token' => $stranger['token']])->status());

        // 处置器对非 PUBLIC 状态 / 不存在的罐头返回 null（举报保留有效状态等待人工复核）
        $handler = new CanModerationHandler();
        $this->assertNull($handler->applyAutoModeration($privateCan));
        $this->assertNull($handler->applyAutoModeration(UuidV7::generate()));
        $this->assertSame('PRIVATE', DB::table('cans')->where('id', $privateCan)->value('visibility'));

        // 已隐藏的罐头再处置：仍返回 null，状态不被重写
        $this->assertNull($handler->applyAutoModeration($publicCan));
        $this->assertSame(0, (int) DB::table('reports')->where('status', 1)->count(), '本用例的举报已随处置结案');
    }

    public function testSelfReportIsRejectedForOwnCan(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $canId = $this->createCanViaHttp($alice)['id'];

        $this->assertBusinessError(
            fn () => $this->reports->submit($alice['id'], 'CAN', $canId, 'YP'),
            10001, 400, '不能举报自己的内容',
        );
    }
}
