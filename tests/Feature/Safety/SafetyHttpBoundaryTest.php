<?php

declare(strict_types=1);

namespace tests\Feature\Safety;

use app\exception\ErrorCode;
use app\Modules\Identity\Contract\UserBlockCheckerInterface;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use app\Modules\Safety\Service\BlockService;
use app\Modules\Safety\Service\ModerationService;
use app\Modules\Safety\Service\ReportService;
use app\Modules\Safety\Service\TargetRegistry;
use app\support\UuidV7;
use Illuminate\Support\Facades\DB;
use support\Container;
use tests\Support\HttpKernel;
use tests\Support\HttpResponse;
use tests\Support\StubTargetResolver;
use Throwable;

/**
 * Safety 真实路由边界（HttpKernel 进程内分发）：严格 JSON、字段白名单、
 * 拒绝 USER 载体、限流 429、未登录 401，以及拉黑 / 举报的完整 HTTP 闭环。
 */
final class SafetyHttpBoundaryTest extends SafetyTestCase
{
    private int $ipSequence = 0;

    /** 生产装配注册表里登记的 CAN 桩（含测试目标映射） */
    private StubTargetResolver $httpCanResolver;

    protected function setUp(): void
    {
        parent::setUp();
        HttpKernel::boot();
        // 生产装配的 TargetRegistry 是进程内单例：以同构的桩映射整体替换绑定（注册表无运行期注册入口），
        // 保留 CAN 桩引用供登记目标。注册表无变更入口，因此还要重置已缓存它引用的单例
        // （BlockService / ReportService 等），让 HTTP 路径按新映射重建。
        $container = Container::getInstance();
        $this->httpCanResolver = new StubTargetResolver('CAN');
        $container->forgetInstance(TargetRegistry::class);
        $container->instance(TargetRegistry::class, new TargetRegistry([
            'CAN' => $this->httpCanResolver,
            'COMMENT' => new StubTargetResolver('COMMENT'),
            'CONVERSATION' => new StubTargetResolver('CONVERSATION'),
        ]));
        foreach ([BlockService::class, ReportService::class, ModerationService::class, SafetyFacadeInterface::class, UserBlockCheckerInterface::class] as $cached) {
            $container->forgetInstance($cached);
        }
    }

    protected function tearDown(): void
    {
        // 恢复生产装配绑定，避免影响同进程后续测试
        Container::getInstance()->forgetInstance(TargetRegistry::class);
        require config_path('container.php');
        parent::tearDown();
    }

    /** @throws Throwable */
    public function testSafetyRoutesRequireSession(): void
    {
        $kernel = HttpKernel::boot();
        $requests = [
            ['POST', '/v1/blocks/by-target', ['json' => ['target_type' => 'CAN', 'target_id' => UuidV7::generate()]]],
            ['GET', '/v1/blocks', []],
            ['DELETE', '/v1/blocks/' . UuidV7::generate(), []],
            ['POST', '/v1/reports', ['json' => ['target_type' => 'CAN', 'target_id' => UuidV7::generate(), 'reason' => 'YP']]],
        ];
        foreach ($requests as [$method, $path, $options]) {
            $response = $kernel->request($method, $path, $options);
            $this->assertSame(401, $response->status(), "$method $path 未登录必须 401");
            $this->assertSame(ErrorCode::UNAUTHORIZED, $response->json()['code']);
        }
    }

    /** @throws Throwable */
    public function testBlockEndpointEnforcesStrictJsonAndWhitelistAndRefusesUserCarrier(): void
    {
        $kernel = HttpKernel::boot();
        $alice = $this->registerVia('wechat', 'boundary-alice');
        $token = $alice['access_token'];
        $post = fn (array $options): HttpResponse => $kernel->request('POST', '/v1/blocks/by-target', ['token' => $token, 'remoteIp' => $this->nextIp()] + $options);

        // 严格 JSON 边界：非法报文、表单、缺失媒体类型都是 400 INVALID_PARAM
        $invalidBodies = [
            'broken json' => ['rawBody' => '{bad'],
            'json list' => ['rawBody' => '[]'],
            'form' => ['contentType' => 'application/x-www-form-urlencoded', 'rawBody' => 'target_type=CAN'],
            'no content type' => ['rawBody' => '{}', 'headers' => ['Content-Type' => null]],
        ];
        foreach ($invalidBodies as $label => $options) {
            $response = $post($options);
            $this->assertSame(400, $response->status(), $label);
            $this->assertSame(ErrorCode::INVALID_PARAM, $response->json()['code'], $label);
        }

        // 字段白名单与严格类型：未知字段、USER 载体、非法枚举、非 UUID 一律 400
        $invalidPayloads = [
            'unknown field' => ['target_type' => 'CAN', 'target_id' => UuidV7::generate(), 'user_id' => UuidV7::generate()],
            'USER carrier' => ['target_type' => 'USER', 'target_id' => UuidV7::generate()],
            'unknown carrier' => ['target_type' => 'SEA', 'target_id' => UuidV7::generate()],
            'carrier case' => ['target_type' => 'can', 'target_id' => UuidV7::generate()],
            'target_id type' => ['target_type' => 'CAN', 'target_id' => 123],
            'missing target_id' => ['target_type' => 'CAN'],
        ];
        foreach ($invalidPayloads as $label => $payload) {
            $response = $post(['json' => $payload]);
            $this->assertSame(400, $response->status(), $label);
            $this->assertSame(ErrorCode::INVALID_PARAM, $response->json()['code'], $label);
        }

        // 合法请求 201 + 白名单字段
        $target = UuidV7::generate();
        DB::table('users')->insert(['id' => $target, 'nickname' => '目标', 'terms_version' => '1.0', 'privacy_version' => '1.0', 'terms_accepted_at' => '2026-12-01 00:00:00+00', 'created_at' => '2026-12-01 00:00:00+00']);
        $canId = $this->registerHttpCanTarget($target);
        $created = $post(['json' => ['target_type' => 'CAN', 'target_id' => $canId]]);
        $this->assertSame(201, $created->status(), $created->rawBody());
        $this->assertSame(['id', 'source_type', 'display_label', 'created_at'], array_keys($created->json()['data']));
        $this->assertStringNotContainsString($target, $created->rawBody(), '响应不得暴露对方 user_id');

        // 大写 target_id 与小写等价：HTTP 入口归一化后命中同一拉黑关系，按重复 409 处理
        $upper = $post(['json' => ['target_type' => 'CAN', 'target_id' => strtoupper($canId)]]);
        $this->assertSame(409, $upper->status(), '大写形式必须归一化为同一目标');
        $this->assertSame(ErrorCode::ALREADY_BLOCKED, $upper->json()['code']);

        // 列表与解除
        $list = $kernel->request('GET', '/v1/blocks', ['token' => $token]);
        $this->assertSame(200, $list->status());
        $this->assertSame(['items', 'next_cursor'], array_keys($list->json()['data']));
        $this->assertCount(1, $list->json()['data']['items']);
        $this->assertNull($list->json()['data']['next_cursor']);

        $deleted = $kernel->request('DELETE', '/v1/blocks/' . $created->json()['data']['id'], ['token' => $token]);
        $this->assertSame(204, $deleted->status());
        $again = $kernel->request('DELETE', '/v1/blocks/' . $created->json()['data']['id'], ['token' => $token]);
        $this->assertSame(404, $again->status());
    }

    /** @throws Throwable */
    public function testReportEndpointValidatesReasonAndReturnsDuplicatedOnReplay(): void
    {
        $kernel = HttpKernel::boot();
        $alice = $this->registerVia('wechat', 'boundary-reporter');
        $token = $alice['access_token'];
        $ownerId = UuidV7::generate();
        DB::table('users')->insert(['id' => $ownerId, 'nickname' => '目标', 'terms_version' => '1.0', 'privacy_version' => '1.0', 'terms_accepted_at' => '2026-12-01 00:00:00+00', 'created_at' => '2026-12-01 00:00:00+00']);
        $canId = $this->registerHttpCanTarget($ownerId);

        foreach ([
            ['target_type' => 'CAN', 'target_id' => $canId, 'reason' => 'SPAM'],
            ['target_type' => 'CAN', 'target_id' => $canId, 'reason' => null],
            ['target_type' => 'USER', 'target_id' => $canId, 'reason' => 'YP'],
            ['target_type' => 'CAN', 'target_id' => 'not-a-uuid', 'reason' => 'YP'],
        ] as $payload) {
            $response = $kernel->request('POST', '/v1/reports', ['token' => $token, 'remoteIp' => $this->nextIp(), 'json' => $payload]);
            $this->assertSame(400, $response->status(), json_encode($payload));
            $this->assertSame(ErrorCode::INVALID_PARAM, $response->json()['code']);
        }

        $created = $kernel->request('POST', '/v1/reports', ['token' => $token, 'json' => ['target_type' => 'CAN', 'target_id' => $canId, 'reason' => 'YP']]);
        $this->assertSame(201, $created->status(), $created->rawBody());
        $data = $created->json()['data'];
        $this->assertSame(['id', 'target_type', 'target_id', 'status'], array_keys($data));
        $this->assertSame(1, $data['status']);
        $this->assertSame($canId, $data['target_id']);
        $this->assertArrayNotHasKey('weight', $data, '响应不暴露累计权重');

        // 大写 target_id：HTTP 入口归一化为小写，重复举报按同一目标 409
        $uppercase = $kernel->request('POST', '/v1/reports', ['token' => $token, 'remoteIp' => $this->nextIp(), 'json' => ['target_type' => 'CAN', 'target_id' => strtoupper($canId), 'reason' => 'YP']]);
        $this->assertSame(409, $uppercase->status());
        $this->assertSame(ErrorCode::REPORT_DUPLICATED, $uppercase->json()['code']);

        $duplicate = $kernel->request('POST', '/v1/reports', ['token' => $token, 'remoteIp' => $this->nextIp(), 'json' => ['target_type' => 'CAN', 'target_id' => $canId, 'reason' => 'AD']]);
        $this->assertSame(409, $duplicate->status());
        $this->assertSame(ErrorCode::REPORT_DUPLICATED, $duplicate->json()['code']);
    }

    /** @throws Throwable */
    public function testBlockAndReportScenesRateLimitPerUser(): void
    {
        $kernel = HttpKernel::boot();
        $alice = $this->registerVia('wechat', 'boundary-limiter');
        $token = $alice['access_token'];
        $ownerId = UuidV7::generate();
        DB::table('users')->insert(['id' => $ownerId, 'nickname' => '目标', 'terms_version' => '1.0', 'privacy_version' => '1.0', 'terms_accepted_at' => '2026-12-01 00:00:00+00', 'created_at' => '2026-12-01 00:00:00+00']);
        $canId = $this->registerHttpCanTarget($ownerId);

        // 清掉同用户的残留计数（跨运行可能残留自上一次的窗口）
        $this->flushRedisKeys(["rl:sliding:safety.block:user:{$alice['user']['id']}", "rl:sliding:safety.report:user:{$alice['user']['id']}"]);

        $blockLimit = (int) config('rate_limit.safety.block.limit');
        $reportLimit = (int) config('rate_limit.safety.report.limit');
        $this->assertSame(30, $blockLimit);
        $this->assertSame(20, $reportLimit);

        // block 场景（阈值取自真实 config）：前 blockLimit 次放行，第 blockLimit+1 次 429
        $statuses = [];
        for ($i = 0; $i <= $blockLimit; $i++) {
            $statuses[] = $kernel->request('POST', '/v1/blocks/by-target', ['token' => $token, 'json' => ['target_type' => 'CAN', 'target_id' => $canId]])->status();
        }
        $this->assertSame(201, $statuses[0]);
        $this->assertSame(409, $statuses[$blockLimit - 1], '窗口内的重复拉黑按业务 409 处理，但仍计数');
        $this->assertSame(429, $statuses[$blockLimit]);
        $this->assertSame(ErrorCode::RATE_LIMITED, $kernel->request('POST', '/v1/blocks/by-target', ['token' => $token, 'json' => ['target_type' => 'CAN', 'target_id' => $canId]])->json()['code']);

        $options = ['remoteIp' => '192.0.2.88', 'token' => $token, 'json' => ['target_type' => 'CAN', 'target_id' => $canId]];
        $this->assertSame(429, $kernel->request('POST', '/v1/blocks/by-target', $options)->status(), '换 IP 不重置用户额度');
        $options['token'] = $this->registerVia('wechat', 'boundary-second')['access_token'];
        $options['remoteIp'] = '203.0.113.10';
        $this->assertSame(201, $kernel->request('POST', '/v1/blocks/by-target', $options)->status(), '同 IP 的用户各自计数');

        // report 场景独立计数：首次举报用已登记目标（201），其后目标未注册（404），都参与计数
        $reportStatuses = [];
        for ($i = 0; $i <= $reportLimit; $i++) {
            $reportStatuses[] = $kernel->request('POST', '/v1/reports', ['token' => $token, 'json' => [
                'target_type' => 'CAN', 'target_id' => $i === 0 ? $canId : UuidV7::generate(), 'reason' => 'YP',
            ]])->status();
        }
        $this->assertSame(201, $reportStatuses[0]);
        $this->assertSame(404, $reportStatuses[$reportLimit - 1], '目标不存在的举报按业务 404 处理，但仍计数');
        $this->assertSame(429, $reportStatuses[$reportLimit]);
    }

    private function nextIp(): string
    {
        // 198.18.0.0/15 是基准测试专用网段，不会与真实客户端混淆
        $n = ++$this->ipSequence + random_int(0, 60000);

        return '198.18.' . (intdiv($n, 256) % 256) . '.' . ($n % 256);
    }

    /** 在生产装配的 CAN 桩上登记 targetId → 底层用户，返回 targetId */
    private function registerHttpCanTarget(string $ownerId): string
    {
        $targetId = UuidV7::generate();
        $this->httpCanResolver->add($targetId, $ownerId);

        return $targetId;
    }
}
