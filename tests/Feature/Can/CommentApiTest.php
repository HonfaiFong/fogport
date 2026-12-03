<?php

declare(strict_types=1);

namespace tests\Feature\Can;

use app\exception\ErrorCode;
use app\Modules\Can\Model\Comment;
use app\Modules\Can\Service\CommentModerationHandler;
use app\support\UuidV7;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 评论（真实 HTTP）：单帖身份锁定、引用规则、可见性与拉黑过滤、
 * FOLDED 占位与 reply_to 归 null、限流、内容边界。
 */
final class CommentApiTest extends CanTestCase
{
    public function testPostCommentWritesRowIncrementsCountAndBuildsIdentity(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $canId = $this->createCanViaHttp($alice)['id'];

        $view = $this->postJson($bob, "/v1/cans/$canId/comments", ['content' => '第一层回音', 'identity_mode' => 'REAL'], 201);
        $this->assertSame(
            ['id', 'reply_to_id', 'content', 'status', 'created_at', 'author'],
            array_keys($view),
        );
        $this->assertNull($view['reply_to_id']);
        $this->assertSame(1, $view['status']);
        $this->assertSame('REAL', $view['author']['mode']);
        $this->assertSame($bob['id'], $view['author']['user_id']);

        // reply_count 与实际变化同事务 +1；participant 首条身份锁定
        $this->assertSame(1, (int) DB::table('cans')->where('id', $canId)->value('reply_count'));
        $op = $this->opParticipant($canId, $bob['id']);
        $this->assertSame('REAL', $op->identity_mode);
        $this->assertSame($this->expectedScopedToken($canId, $bob['id']), $op->scoped_token);
    }

    public function testFirstCommentLocksIdentityAndMismatchIs409(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $opPersona = $this->personas->create($alice['id'], '甲分身', null, null);
        // 罐头以 PERSONA 发布：楼主在本帖的身份即锁定为该分身
        $canId = $this->createCanViaHttp($alice, ['identity_mode' => 'PERSONA', 'persona_id' => $opPersona['id']])['id'];
        $persona1 = $this->personas->create($bob['id'], '乙分身', null, null);
        $persona2 = $this->personas->create($bob['id'], '乙二号', null, null);
        $post = fn (array $payload): array => $this->postJson($bob, "/v1/cans/$canId/comments", $payload, 201);

        // 首条 PERSONA 用大写分身 UUID：与 PG uuid 同义，归一化后 201 并锁定全帖身份
        $first = $post(['content' => 'c1', 'identity_mode' => 'PERSONA', 'persona_id' => strtoupper($persona1['id'])]);
        $this->assertSame('PERSONA', $first['author']['mode']);
        $this->assertSame($this->expectedScopedToken($canId, $bob['id']), $first['author']['scoped_token']);
        $token = $first['author']['scoped_token'];

        // 同一分身换大小写继续发言：仍 201（归一化后命中同一条身份），scoped_token 稳定
        $again = $post(['content' => 'c4', 'identity_mode' => 'PERSONA', 'persona_id' => strtoupper($persona1['id'])]);
        $this->assertSame($token, $again['author']['scoped_token'], '同帖分身 scoped_token 稳定');
        $this->assertSame(2, (int) DB::table('cans')->where('id', $canId)->value('reply_count'), '两次合法续评计数一致');

        // 模式不一致 / 换分身（含大写变体）一律 409 CAN_IDENTITY_LOCKED，且不写新行
        foreach ([
            'switch to REAL' => ['content' => 'c2', 'identity_mode' => 'REAL'],
            'switch persona' => ['content' => 'c3', 'identity_mode' => 'PERSONA', 'persona_id' => $persona2['id']],
            'switch persona uppercase' => ['content' => 'c5', 'identity_mode' => 'PERSONA', 'persona_id' => strtoupper($persona2['id'])],
        ] as $label => $payload) {
            $this->assertCommentPostError($bob, $canId, $payload, ErrorCode::CAN_IDENTITY_LOCKED, 409, $label);
        }
        $this->assertSame(2, DB::table('comments')->count(), '409 不写新行');
        $this->assertSame(2, (int) DB::table('cans')->where('id', $canId)->value('reply_count'));

        // 楼主沿用发布身份评论：作者视图 is_op = true（楼主由 author_user_id 推导）
        $opComment = $this->postJson($alice, "/v1/cans/$canId/comments", ['content' => '楼主也说话', 'identity_mode' => 'PERSONA', 'persona_id' => $opPersona['id']], 201);
        $this->assertTrue($opComment['author']['is_op']);
    }

    /**
     * 多进程并发首评：同一用户对同一罐头用两种合法身份（REAL / PERSONA）同时发出首评，
     * 父罐行锁 + 单帖身份锁串行后只允许一个成功（201），另一个 409 CAN_IDENTITY_LOCKED；
     * 恰好一条参与记录、一条评论、reply_count = 1。
     */
    public function testConcurrentFirstCommentsWithTwoIdentitiesElectExactlyOne(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $canId = $this->createCanViaHttp($alice)['id'];
        $persona = $this->personas->create($bob['id'], '并发分身', null, null);

        $worker = __DIR__ . '/fixtures/comment-worker.php';
        $environment = getenv();
        $environment['CAN_WORKER_START_AT'] = sprintf('%.6F', microtime(true) + 1.2);
        $jobs = [
            ['user_id' => $bob['id'], 'can_id' => $canId, 'content' => '真身首评', 'identity_mode' => 'REAL'],
            ['user_id' => $bob['id'], 'can_id' => $canId, 'content' => '分身首评', 'identity_mode' => 'PERSONA', 'persona_id' => $persona['id']],
        ];

        $processes = [];
        foreach ($jobs as $index => $job) {
            $environment['CAN_WORKER_JOB'] = json_encode($job);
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

        // 恰好一个 201，一个 409 CAN_IDENTITY_LOCKED（与到达顺序无关）
        $succeeded = array_values(array_filter($results, static fn (array $r): bool => $r['ok']));
        $locked = array_values(array_filter($results, static fn (array $r): bool => !$r['ok']));
        $this->assertCount(1, $succeeded, '两种身份并发首评只允许一个成功：' . json_encode($results));
        $this->assertCount(1, $locked);
        $this->assertSame(ErrorCode::CAN_IDENTITY_LOCKED, $locked[0]['code']);
        $this->assertSame(409, $locked[0]['http_status']);

        // 落库收敛：楼主 OP 参与记录之外，bob 恰好一条参与记录；一条评论、计数 1
        $this->assertSame(1, DB::table('comments')->where('can_id', $canId)->count());
        $this->assertSame(1, DB::table('can_participants')->where('can_id', $canId)->where('user_id', $bob['id'])->count(), 'bob 恰好一条参与记录');
        $this->assertSame(1, (int) DB::table('cans')->where('id', $canId)->value('reply_count'));
    }

    public function testReplyRulesSameCanVisibleNormalTargetOnly(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $carol = $this->makeCanUser();
        $canId = $this->createCanViaHttp($alice)['id'];
        $this->flushCanRateLimits([$bob['id']], 'comment');

        $root = $this->postJson($alice, "/v1/cans/$canId/comments", ['content' => '根评论', 'identity_mode' => 'REAL'], 201);
        $reply = $this->postJson($bob, "/v1/cans/$canId/comments", ['content' => '引用回复', 'identity_mode' => 'REAL', 'reply_to_id' => $root['id']], 201);
        $this->assertSame($root['id'], $reply['reply_to_id']);

        // 不存在 / 折叠 / 删除的引用目标一律 404 COMMENT_NOT_FOUND；非法 UUID 在边界 400
        $folded = $this->postJson($carol, "/v1/cans/$canId/comments", ['content' => '将被折叠', 'identity_mode' => 'REAL'], 201);
        $deleted = $this->postJson($carol, "/v1/cans/$canId/comments", ['content' => '将被删除', 'identity_mode' => 'REAL'], 201);
        DB::table('comments')->where('id', $folded['id'])->update(['status' => Comment::STATUS_FOLDED]);
        DB::table('comments')->where('id', $deleted['id'])->update(['status' => Comment::STATUS_DELETED]);
        foreach ([
            'missing' => [UuidV7::generate(), ErrorCode::COMMENT_NOT_FOUND, 404],
            'folded' => [$folded['id'], ErrorCode::COMMENT_NOT_FOUND, 404],
            'deleted' => [$deleted['id'], ErrorCode::COMMENT_NOT_FOUND, 404],
        ] as $label => [$target, $code, $status]) {
            $this->assertCommentPostError($bob, $canId, ['content' => 'x', 'identity_mode' => 'REAL', 'reply_to_id' => $target], $code, $status, $label);
        }
        $this->assertCommentPostError($bob, $canId, ['content' => 'x', 'identity_mode' => 'REAL', 'reply_to_id' => 'not-a-uuid'], ErrorCode::INVALID_PARAM, 400, 'malformed');

        // 引用被拉黑作者的评论 → 404（对当前用户不可见）
        $carolComment = $this->postJson($carol, "/v1/cans/$canId/comments", ['content' => 'carol 的话', 'identity_mode' => 'REAL'], 201);
        $this->blocks->blockUsersInternal($bob['id'], $carol['id'], 'CAN', '一条罐头');
        $this->flushCanRateLimits([$bob['id']], 'comment');
        $this->assertCommentPostError($bob, $canId, ['content' => 'x', 'identity_mode' => 'REAL', 'reply_to_id' => $carolComment['id']], ErrorCode::COMMENT_NOT_FOUND, 404, '拉黑作者目标');

        // 跨罐引用 → 404（服务先于约束校验）
        $otherCan = $this->createCanViaHttp($alice)['id'];
        $this->flushCanRateLimits([$bob['id']], 'comment');
        $this->assertCommentPostError($bob, $otherCan, ['content' => 'x', 'identity_mode' => 'REAL', 'reply_to_id' => $root['id']], ErrorCode::COMMENT_NOT_FOUND, 404, '跨罐引用');
    }

    public function testCommentListFiltersFoldsAndNullifiesInvisibleReplies(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $carol = $this->makeCanUser();
        $canId = $this->createCanViaHttp($alice)['id'];
        $this->flushCanRateLimits([$alice['id'], $bob['id'], $carol['id']], 'comment');

        $first = $this->postJson($alice, "/v1/cans/$canId/comments", ['content' => '根', 'identity_mode' => 'REAL'], 201);
        $this->postJson($bob, "/v1/cans/$canId/comments", ['content' => '回复根', 'identity_mode' => 'REAL', 'reply_to_id' => $first['id']], 201);
        $carolComment = $this->postJson($carol, "/v1/cans/$canId/comments", ['content' => 'carol', 'identity_mode' => 'REAL'], 201);
        $this->postJson($bob, "/v1/cans/$canId/comments", ['content' => '回复 carol', 'identity_mode' => 'REAL', 'reply_to_id' => $carolComment['id']], 201);

        // FOLDED 占位：正文 / 作者 null，行仍在（走真实处置路径，reply_count 同步 -1）；DELETED 排除
        (new CommentModerationHandler())->applyAutoModeration($carolComment['id']);
        $this->assertSame(Comment::STATUS_FOLDED, (int) DB::table('comments')->where('id', $carolComment['id'])->value('status'));
        $list = $this->commentList($bob, $canId, 20, null);
        $this->assertCount(4, $list['items']);
        $foldedView = $list['items'][2];
        $this->assertSame(2, $foldedView['status']);
        $this->assertNull($foldedView['content']);
        $this->assertNull($foldedView['author']);
        // 引用不可见（已折叠）→ reply_to_id 归 null
        $this->assertNull($list['items'][3]['reply_to_id'], '引用已折叠评论时 reply_to_id 归 null');
        $this->assertSame($first['id'], $list['items'][1]['reply_to_id'], '可见引用原样保留');

        // carol 被拉黑后：bob 的列表库侧排除 carol 的评论（含 FOLDED 占位）
        $this->blocks->blockUsersInternal($bob['id'], $carol['id'], 'CAN', '一条罐头');
        $after = $this->commentList($bob, $canId, 20, null);
        $this->assertCount(3, $after['items']);
        $this->assertNotContains($carolComment['id'], array_column($after['items'], 'id'));
        // reply_count 是全帖正常评论数，不随读者拉黑变化
        $detail = $this->kernel()->request('GET', "/v1/cans/$canId", ['token' => $bob['token']]);
        $this->assertSame(3, $detail->json()['data']['reply_count']);

        // 排序旧→新
        $createdAt = array_column($after['items'], 'created_at');
        $sorted = $createdAt;
        sort($sorted);
        $this->assertSame($sorted, $createdAt);
    }

    public function testCommentPaginationCursorBindingAndClamp(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $other = $this->makeCanUser();
        $canId = $this->createCanViaHttp($alice)['id'];
        $otherCan = $this->createCanViaHttp($alice)['id'];
        $this->flushCanRateLimits([$other['id']], 'comment');

        $ids = [];
        for ($i = 0; $i < 25; $i++) {
            if ($i > 0 && $i % 8 === 0) {
                $this->flushCanRateLimits([$other['id']], 'comment');
            }
            $ids[] = $this->postJson($other, "/v1/cans/$canId/comments", ['content' => "c$i", 'identity_mode' => 'REAL'], 201)['id'];
        }

        $first = $this->commentList($alice, $canId, 20, null);
        $this->assertCount(20, $first['items']);
        $this->assertSame($ids[0], $first['items'][0]['id'], '旧→新');
        $this->assertIsString($first['next_cursor']);
        $second = $this->commentList($alice, $canId, 20, $first['next_cursor']);
        $this->assertCount(5, $second['items']);
        $this->assertNull($second['next_cursor']);
        $this->assertSame([], array_intersect(array_column($first['items'], 'id'), array_column($second['items'], 'id')));

        // limit 收敛与非法输入统一 400
        $this->assertCount(1, $this->commentList($alice, $canId, 0, null)['items']);
        foreach (["limit=abc", 'limit=2.5'] as $query) {
            $response = $this->kernel()->request('GET', "/v1/cans/$canId/comments?$query", ['token' => $alice['token']]);
            $this->assertSame(400, $response->status(), $query);
        }
        // 游标跨罐复用 400
        $response = $this->kernel()->request('GET', "/v1/cans/$otherCan/comments?limit=20&cursor={$first['next_cursor']}", ['token' => $alice['token']]);
        $this->assertSame(400, $response->status());
        $this->assertSame(ErrorCode::INVALID_PARAM, $response->json()['code']);
    }

    public function testCommentGuardsAndLimits(): void
    {
        $this->makeSea(1);
        $this->makeSea(4, ['allow_real_only' => true, 'sort_order' => 40]);
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $canId = $this->createCanViaHttp($alice)['id'];

        // 未登录 401
        $this->assertSame(401, $this->kernel()->request('POST', "/v1/cans/$canId/comments", ['json' => ['content' => 'x', 'identity_mode' => 'REAL']])->status());

        // 敏感词、内容边界（500 / 501）
        $this->assertCommentPostError($bob, $canId, ['content' => '办证加微信', 'identity_mode' => 'REAL'], ErrorCode::CONTENT_BLOCKED, 400, '敏感词');
        $this->assertCommentPostError($bob, $canId, ['content' => str_repeat('雾', 501), 'identity_mode' => 'REAL'], ErrorCode::INVALID_PARAM, 400, '501 字符');
        $view = $this->postJson($bob, "/v1/cans/$canId/comments", ['content' => str_repeat('雾', 498) . "\n。", 'identity_mode' => 'REAL'], 201);
        $this->assertSame(500, mb_strlen($view['content']));
        $this->assertCommentPostError($bob, $canId, ['content' => 'x', 'identity_mode' => 'REAL', 'persona_id' => UuidV7::generate()], ErrorCode::INVALID_PARAM, 400, 'REAL 带分身');

        // allow_real_only 海：楼主发罐后分身评论 400
        $realOnlyCan = $this->createCanViaHttp($alice, ['sea_id' => 4])['id'];
        $persona = $this->personas->create($bob['id'], '丙分身', null, null);
        $this->assertCommentPostError($bob, $realOnlyCan, ['content' => 'x', 'identity_mode' => 'PERSONA', 'persona_id' => $persona['id']], ErrorCode::INVALID_PARAM, 400, '仅真身海分身评论');

        // PRIVATE / DELETED / 拉黑 → 404
        $private = $this->createCanViaHttp($alice, ['visibility' => 'PRIVATE'])['id'];
        $this->assertCommentPostError($bob, $private, ['content' => 'x', 'identity_mode' => 'REAL'], ErrorCode::CAN_NOT_FOUND, 404, '私有罐评论');
        $this->blocks->blockUsersInternal($bob['id'], $alice['id'], 'CAN', '一条罐头');
        $this->assertCommentPostError($bob, $canId, ['content' => 'x', 'identity_mode' => 'REAL'], ErrorCode::CAN_NOT_FOUND, 404, '拉黑后评论');

        // 楼主关闭评论后：连楼主自己也不能再评（403 COMMENT_NOT_ALLOWED）
        DB::table('cans')->where('id', $canId)->update(['allow_comment' => false]);
        $this->assertCommentPostError($alice, $canId, ['content' => 'x', 'identity_mode' => 'REAL'], ErrorCode::COMMENT_NOT_ALLOWED, 403, '已关评论');

        // 禁言 403
        $fresh = $this->makeCanUser();
        $freshCan = $this->createCanViaHttp($alice, ['sea_id' => 1, 'content' => $this->contentSeed(9)])['id'];
        DB::table('users')->where('id', $fresh['id'])->update(['status' => 2]);
        $this->assertCommentPostError($fresh, $freshCan, ['content' => 'x', 'identity_mode' => 'REAL'], ErrorCode::FORBIDDEN, 403, '禁言');
    }

    public function testCommentIsRateLimitedPerUser(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $canId = $this->createCanViaHttp($alice)['id'];
        $this->flushCanRateLimits([$bob['id']], 'comment');
        $limit = (int) config('can.rate_limit.comment.limit');
        $this->assertSame(30, $limit);

        for ($i = 0; $i < $limit; $i++) {
            $this->postJson($bob, "/v1/cans/$canId/comments", ['content' => "第 $i 层", 'identity_mode' => 'REAL'], 201);
        }
        $response = $this->kernel()->request('POST', "/v1/cans/$canId/comments", [
            'token' => $bob['token'], 'remoteIp' => '198.18.99.7',
            'json' => ['content' => '超限', 'identity_mode' => 'REAL'],
        ]);
        $this->assertSame(429, $response->status());
        $this->assertSame(ErrorCode::RATE_LIMITED, $response->json()['code']);
    }

    /**
     * @return array{items: list<array>, next_cursor: ?string}
     * @throws Throwable
     */
    private function commentList(array $viewer, string $canId, int $limit, ?string $cursor): array
    {
        $query = "limit=$limit" . ($cursor !== null ? "&cursor=$cursor" : '');
        $response = $this->kernel()->request('GET', "/v1/cans/$canId/comments?$query", ['token' => $viewer['token']]);
        $this->assertSame(200, $response->status(), $response->rawBody());

        return $response->json()['data'];
    }

    /** POST 评论错误信封断言 */
    protected function assertCommentPostError(array $viewer, string $canId, array $payload, int $code, int $httpStatus, string $message): void
    {
        $response = $this->kernel()->request('POST', "/v1/cans/$canId/comments", [
            'token' => $viewer['token'],
            'remoteIp' => '198.18.99.7',
            'json' => $payload,
        ]);
        $this->assertSame($httpStatus, $response->status(), "$message: " . $response->rawBody());
        $this->assertSame($code, $response->json()['code'], $message);
    }
}
