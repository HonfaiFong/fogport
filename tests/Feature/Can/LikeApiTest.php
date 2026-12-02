<?php

declare(strict_types=1);

namespace tests\Feature\Can;

use app\exception\ErrorCode;
use app\support\UuidV7;
use Illuminate\Support\Facades\DB;

/**
 * 共鸣（真实 HTTP）：幂等 204、计数只随实际行变更、liked_by_me 批量出站、
 * 可见性裁决、并发同用户重复点赞恰好计数一次。
 */
final class LikeApiTest extends CanTestCase
{
    public function testLikeAndUnlikeAreIdempotentWithAtomicCounts(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $carol = $this->makeCanUser();
        $canId = $this->createCanViaHttp($alice)['id'];
        $kernel = $this->kernel();

        // 首次点赞：204 + 计数 1；重复点赞幂等：仍 204，计数不变
        $this->assertSame(204, $kernel->request('POST', "/v1/cans/$canId/like", ['token' => $bob['token']])->status());
        $this->assertSame(204, $kernel->request('POST', "/v1/cans/$canId/like", ['token' => $bob['token']])->status());
        $this->assertSame(1, (int) DB::table('cans')->where('id', $canId)->value('like_count'));
        $this->assertSame(1, (int) DB::table('can_likes')->where('can_id', $canId)->count());

        // 取消：计数回落；重复取消幂等
        $this->assertSame(204, $kernel->request('DELETE', "/v1/cans/$canId/like", ['token' => $bob['token']])->status());
        $this->assertSame(204, $kernel->request('DELETE', "/v1/cans/$canId/like", ['token' => $bob['token']])->status());
        $this->assertSame(0, (int) DB::table('cans')->where('id', $canId)->value('like_count'));
        $this->assertSame(0, (int) DB::table('can_likes')->where('can_id', $canId)->count());

        // 多用户各自点赞：计数为人数；楼主也可给自己点赞
        $this->assertSame(204, $kernel->request('POST', "/v1/cans/$canId/like", ['token' => $bob['token']])->status());
        $this->assertSame(204, $kernel->request('POST', "/v1/cans/$canId/like", ['token' => $carol['token']])->status());
        $this->assertSame(204, $kernel->request('POST', "/v1/cans/$canId/like", ['token' => $alice['token']])->status());
        $this->assertSame(3, (int) DB::table('cans')->where('id', $canId)->value('like_count'));
    }

    public function testLikedByMeIsBatchRenderedInView(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $this->flushCanRateLimits([$alice['id']]);
        $a = $this->createCanViaHttp($alice)['id'];
        $b = $this->createCanViaHttp($alice)['id'];
        $c = $this->createCanViaHttp($alice)['id'];
        $kernel = $this->kernel();

        $this->assertSame(204, $kernel->request('POST', "/v1/cans/$a/like", ['token' => $bob['token']])->status());
        $this->assertSame(204, $kernel->request('POST', "/v1/cans/$c/like", ['token' => $bob['token']])->status());

        // 列表批量：只有 bob 点过的两罐为 true（一次批查）
        $list = $kernel->request('GET', '/v1/cans?sea_id=1&limit=20', ['token' => $bob['token']])->json()['data']['items'];
        $flags = array_column($list, 'liked_by_me', 'id');
        $this->assertSame([true, false, true], [$flags[$a], $flags[$b], $flags[$c]]);
        $this->assertSame(['id', 'sea_id', 'content', 'visibility', 'allow_comment', 'reply_count', 'like_count', 'created_at', 'author', 'liked_by_me'], array_keys($list[0]));

        // alice 自己未点赞：全 false
        $own = $kernel->request('GET', '/v1/cans?sea_id=1&limit=20', ['token' => $alice['token']])->json()['data']['items'];
        $this->assertSame([false, false, false], array_column($own, 'liked_by_me'));

        // 详情视图同样携带
        $detail = $kernel->request('GET', "/v1/cans/$a", ['token' => $bob['token']])->json()['data'];
        $this->assertTrue($detail['liked_by_me']);
    }

    public function testLikeRequiresVisibleCan(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $kernel = $this->kernel();

        $private = $this->createCanViaHttp($alice, ['visibility' => 'PRIVATE'])['id'];
        $gone = $this->createCanViaHttp($alice)['id'];
        $this->setVisibility($gone, 'DELETED');
        $this->blocks->blockUsersInternal($bob['id'], $alice['id'], 'CAN', '一条罐头');
        $blocked = $this->createCanViaHttp($alice)['id'];

        foreach ([$private, $gone, $blocked, UuidV7::generate(), 'not-a-uuid'] as $target) {
            foreach (['POST', 'DELETE'] as $method) {
                $response = $kernel->request($method, "/v1/cans/$target/like", ['token' => $bob['token']]);
                $this->assertSame(404, $response->status(), "$method $target");
                $this->assertSame(ErrorCode::CAN_NOT_FOUND, $response->json()['code']);
            }
        }
        $this->assertSame(0, (int) DB::table('can_likes')->count());
    }

    public function testLikeIsRateLimitedPerUser(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $canId = $this->createCanViaHttp($alice)['id'];
        $this->flushCanRateLimits([$bob['id']], 'like');
        $limit = (int) config('can.rate_limit.like.limit');
        $this->assertSame(60, $limit);

        for ($i = 0; $i < $limit; $i++) {
            $this->assertSame(204, $this->kernel()->request('POST', "/v1/cans/$canId/like", ['token' => $bob['token']])->status());
        }
        $response = $this->kernel()->request('POST', "/v1/cans/$canId/like", ['token' => $bob['token']]);
        $this->assertSame(429, $response->status());
        $this->assertSame(ErrorCode::RATE_LIMITED, $response->json()['code']);
    }

    /**
     * 多进程并发：同一用户两个进程同时点赞同一罐头，复合主键兜底去重，
     * 两个请求都成功（幂等 204 语义）但 like_count 恰好 +1。
     */
    public function testConcurrentDuplicateLikeCountsOnce(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $canId = $this->createCanViaHttp($alice)['id'];

        $worker = __DIR__ . '/fixtures/like-worker.php';
        $environment = getenv();
        $environment['CAN_WORKER_START_AT'] = sprintf('%.6F', microtime(true) + 1.2);
        $environment['CAN_WORKER_JOB'] = json_encode(['user_id' => $bob['id'], 'can_id' => $canId]);

        $processes = [];
        foreach ([0, 1] as $index) {
            $environment['CAN_WORKER_INDEX'] = (string) $index;
            $processes[] = [proc_open(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($worker), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 4), $environment), $pipes];
        }
        $results = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "工作进程异常退出：$stderr");
            $results[] = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        }

        foreach ($results as $result) {
            $this->assertArrayNotHasKey('error', $result, '并发点赞必须是业务成功：' . json_encode($result));
            $this->assertTrue($result['ok']);
        }
        $this->assertSame(1, (int) DB::table('can_likes')->where('can_id', $canId)->count(), '复合主键恰好保留一行');
        $this->assertSame(1, (int) DB::table('cans')->where('id', $canId)->value('like_count'), '计数只 +1');
    }
}
