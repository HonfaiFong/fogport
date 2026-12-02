<?php

declare(strict_types=1);

namespace tests\Feature\Safety;

use Illuminate\Support\Facades\DB;
use tests\Support\HttpKernel;
use tests\Support\IdentityTestApp;

/**
 * 公开真身主页 GET /v1/users/{userId}（真实路由）：
 * 正常、看自己、双向拉黑 404、解除后恢复、封禁 / 注销 404、非法 UUID 与未登录。
 */
final class PublicProfileTest extends SafetyTestCase
{
    public function testPublicProfileReturnsWhitelistedFieldsForAnyoneNotBlocked(): void
    {
        $kernel = HttpKernel::boot();
        $alice = $this->registerVia('wechat', 'profile-alice');
        $bob = $this->registerVia('wechat', 'profile-bob');

        // 他人视角
        $response = $kernel->request('GET', '/v1/users/' . $bob['user']['id'], ['token' => $alice['access_token']]);
        $this->assertSame(200, $response->status(), $response->rawBody());
        $this->assertSame(['id', 'nickname', 'avatar_url', 'bio', 'gender', 'created_at'], array_keys($response->json()['data']));
        $this->assertSame($bob['user']['id'], $response->json()['data']['id']);
        $this->assertArrayNotHasKey('trust_score', $response->json()['data']);

        // 看自己放行
        $self = $kernel->request('GET', '/v1/users/' . $alice['user']['id'], ['token' => $alice['access_token']]);
        $this->assertSame(200, $self->status());
        $this->assertSame($alice['user']['id'], $self->json()['data']['id']);
    }

    public function testMutualBlockingHidesProfileInBothDirectionsUntilUnblocked(): void
    {
        $kernel = HttpKernel::boot();
        $alice = $this->registerVia('wechat', 'block-alice');
        $bob = $this->registerVia('wechat', 'block-bob');
        $aliceId = $alice['user']['id'];
        $bobId = $bob['user']['id'];

        $this->blocks->blockUsersInternal($aliceId, $bobId, 'CAN', '一条罐头');

        // 双向都 404，且文案与「账号不存在」一致（不区分原因）
        foreach ([['token' => $alice['access_token'], 'viewer' => $aliceId], ['token' => $bob['access_token'], 'viewer' => $bobId]] as $side) {
            $target = $side['viewer'] === $aliceId ? $bobId : $aliceId;
            $response = $kernel->request('GET', '/v1/users/' . $target, ['token' => $side['token']]);
            $this->assertSame(404, $response->status());
            $this->assertSame('账号不存在', $response->json()['message']);
        }

        // 解除后恢复 200
        $this->blocks->unblock($aliceId, DB::table('user_blocks')->where('blocker_user_id', $aliceId)->value('id'));
        foreach ([['token' => $alice['access_token'], 'target' => $bobId], ['token' => $bob['access_token'], 'target' => $aliceId]] as $side) {
            $response = $kernel->request('GET', '/v1/users/' . $side['target'], ['token' => $side['token']]);
            $this->assertSame(200, $response->status(), '解除拉黑后双向恢复可见');
        }
    }

    /** 大写 UUID 访问：PG 比较不区分大小写，但拉黑判定与缓存键必须走小写归一化 */
    public function testUppercaseUuidStillHiddenByBlockAndDoesNotSplitCacheKeys(): void
    {
        $kernel = HttpKernel::boot();
        $alice = $this->registerVia('wechat', 'upper-alice');
        $bob = $this->registerVia('wechat', 'upper-bob');
        $aliceId = $alice['user']['id'];
        $bobId = $bob['user']['id'];

        // 清掉同库其他用例残留的缓存键，保证「全小写键」断言只看到本用例写入的键
        $stale = IdentityTestApp::redis()->command('keys', ['block:rel:*']);
        $this->flushRedisKeys(is_array($stale) ? $stale : []);
        $this->blocks->blockUsersInternal($aliceId, $bobId, 'CAN', '一条罐头');

        // 大写访问同样触发双向拉黑 404；看自己（大写）仍 200
        foreach ([['token' => $bob['access_token'], 'target' => strtoupper($aliceId), 'status' => 404], ['token' => $alice['access_token'], 'target' => strtoupper($bobId), 'status' => 404]] as $case) {
            $response = $kernel->request('GET', '/v1/users/' . $case['target'], ['token' => $case['token']]);
            $this->assertSame($case['status'], $response->status(), "大写 UUID 访问 {$case['target']} 必须仍被双向拉黑拦截");
            $this->assertSame('账号不存在', $response->json()['message']);
        }
        $self = $kernel->request('GET', '/v1/users/' . strtoupper($aliceId), ['token' => $alice['access_token']]);
        $this->assertSame(200, $self->status(), '大写形式看自己放行');

        // 大写访问只读小写缓存键：Redis 中不存在任何含大写的 block:rel 键
        $keys = IdentityTestApp::redis()->command('keys', ['block:rel:*']);
        $this->assertNotEmpty($keys);
        foreach ($keys as $key) {
            $this->assertSame(strtolower($key), $key, "缓存键被大写访问分裂：$key");
        }
    }

    public function testBannedOrDeletedAccountsAndInvalidUuidsAreUniformNotFound(): void
    {
        $kernel = HttpKernel::boot();
        $alice = $this->registerVia('wechat', 'profile-viewer');
        $token = $alice['access_token'];

        // 封禁 → 404
        $banned = $this->registerVia('wechat', 'profile-banned');
        DB::table('users')->where('id', $banned['user']['id'])->update(['status' => 3]);
        $this->assertSame(404, $kernel->request('GET', '/v1/users/' . $banned['user']['id'], ['token' => $token])->status());

        // 注销 → 404
        $deleted = $this->registerVia('wechat', 'profile-deleted');
        DB::table('users')->where('id', $deleted['user']['id'])->delete();
        $this->assertSame(404, $kernel->request('GET', '/v1/users/' . $deleted['user']['id'], ['token' => $token])->status());

        // 非法 UUID → 404（不是 400，防枚举口径统一）
        foreach (['not-a-uuid', '019b0000-0000-7000-8000-00000000zzzz'] as $invalid) {
            $this->assertSame(404, $kernel->request('GET', '/v1/users/' . $invalid, ['token' => $token])->status());
        }

        // 未登录 → 401
        $existing = $alice['user']['id'];
        $this->assertSame(401, $kernel->request('GET', '/v1/users/' . $existing)->status());
    }
}
