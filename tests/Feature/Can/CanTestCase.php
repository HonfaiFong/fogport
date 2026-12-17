<?php

declare(strict_types=1);

namespace tests\Feature\Can;

use app\Modules\Identity\Service\PersonaService;
use app\Modules\Safety\Service\BlockService;
use app\Modules\Safety\Service\TargetRegistry;
use app\support\HmacSigner;
use app\support\UuidV7;
use Illuminate\Support\Facades\DB;
use tests\Feature\Identity\IdentityTestCase;
use tests\Support\HttpKernel;
use tests\Support\IdentityTestApp;
use Throwable;

/**
 * Can 集成测试基类：真实 PostgreSQL + Redis（IdentityTestCase 的 IDENTITY_TEST_* 门控），
 * 接口用例走 HttpKernel 的真实路由 / 中间件 / 控制器栈。
 */
abstract class CanTestCase extends IdentityTestCase
{
    protected PersonaService $personas;

    protected BlockService $blocks;

    protected function setUp(): void
    {
        parent::setUp();
        HttpKernel::boot();
        $this->personas = IdentityTestApp::services()['personas'];
        $this->blocks = new BlockService(new TargetRegistry([]));
    }

    /** 走真实 HTTP 发布一个罐头（默认 REAL / PUBLIC），返回响应 data */
    protected function createCanViaHttp(array $session, array $overrides = []): array
    {
        $payload = array_merge([
            'sea_id' => 1,
            'content' => '一条测试罐头',
            'identity_mode' => 'REAL',
        ], $overrides);

        return $this->postJson($session, '/v1/cans', $payload, 201);
    }

    /** @throws Throwable */
    protected function postJson(array $session, string $path, array $payload, int $expectStatus, string $label = ''): array
    {
        $response = $this->kernel()->request('POST', $path, [
            'token' => $session['token'] ?? $session['access_token'] ?? '',
            'remoteIp' => '198.18.99.7',
            'json' => $payload,
        ]);
        $this->assertSame($expectStatus, $response->status(), ($label !== '' ? "$label: " : '') . $response->rawBody());

        return $response->json()['data'];
    }

    protected function kernel(): HttpKernel
    {
        return HttpKernel::boot();
    }

    /** 清掉一批用户某场景的限流桶（跨用例 / 批量操作时防 429），默认发帖场景 */
    protected function flushCanRateLimits(array $userIds, string $scene = 'can'): void
    {
        $keys = array_map(static fn (string $userId): string => "rl:sliding:can.$scene:user:$userId", $userIds);
        IdentityTestApp::redis()->command('del', $keys);
    }

    /** 测试 fixture：插入一个占位情绪海（正式板块由部署配置，不经迁移播种；真实文案未授权）。
     * 严格 insert：重复主键 / slug 直接抛错暴露样板缺陷（Chat 样例的重复建海在 ChatTestCase 局部幂等） */
    protected function makeSea(int $id, array $overrides = []): void
    {
        DB::table('seas')->insert(array_merge([
            'id' => $id,
            'slug' => "sea-$id",
            'name' => "测试海 $id",
            'warning_banner' => null,
            'allow_real_only' => false,
            'sort_order' => $id * 10,
        ], $overrides));
    }

    /** 创建一个用户（可指定信任分），返回 {id, session, token} */
    protected function makeCanUser(?string $credential = null, int $trustScore = 10): array
    {
        $session = $this->registerVia('wechat', $credential ?? ('can-' . bin2hex(random_bytes(8))));
        if ($trustScore !== 10) {
            DB::table('users')->where('id', $session['user']['id'])->update(['trust_score' => $trustScore]);
        }

        return [
            'id' => $session['user']['id'],
            'session' => $session,
            'token' => $session['access_token'],
        ];
    }

    /** 直接把罐头置为指定可见性（模拟暗隐藏 / 状态迁移） */
    protected function setVisibility(string $canId, string $visibility): void
    {
        DB::table('cans')->where('id', $canId)->update(['visibility' => $visibility]);
    }

    /** 楼主身份：按 (can_id, author_user_id) 组合匹配（无持久化楼主标记） */
    protected function opParticipant(string $canId, string $authorUserId): ?object
    {
        return DB::table('can_participants')->where('can_id', $canId)->where('user_id', $authorUserId)->first();
    }

    /** 楼主分身的期望 scoped_token（HmacSigner 同源签名） */
    protected function expectedScopedToken(string $canId, string $userId): string
    {
        return HmacSigner::scopedToken($canId, $userId, HttpKernel::SCOPED_TOKEN_SECRET);
    }

    /** 造 N 个罐头的轻量载荷 */
    protected function contentSeed(int $n): string
    {
        return "内容种子 $n " . UuidV7::generate();
    }
}
