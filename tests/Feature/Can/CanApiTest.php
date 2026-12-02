<?php

declare(strict_types=1);

namespace tests\Feature\Can;

use app\exception\ErrorCode;
use app\support\UuidV7;
use Illuminate\Support\Facades\DB;

/**
 * 情绪海与文字罐头（真实 HTTP，HttpKernel 进程内分发）：
 * 海列表、发布（真身 / 分身身份规则、敏感词、限流、严格 JSON）、
 * 海列表分页与可见性、详情与删除、UUID 归一化与统一 404。
 */
final class CanApiTest extends CanTestCase
{
    public function testSeasListRequiresAuthAndReturnsWhitelistedOrderedMetadata(): void
    {
        $kernel = $this->kernel();
        $this->assertSame(401, $kernel->request('GET', '/v1/seas')->status());

        $this->makeSea(2, ['warning_banner' => '测试雷区预警', 'sort_order' => 20]);
        $this->makeSea(1, ['allow_real_only' => true, 'sort_order' => 10]);

        $alice = $this->makeCanUser();
        $response = $kernel->request('GET', '/v1/seas', ['token' => $alice['token']]);
        $this->assertSame(200, $response->status(), $response->rawBody());
        $seas = $response->json()['data'];
        $this->assertCount(2, $seas);
        // sort_order 升序：id 1（allow_real_only）在前
        $this->assertSame(1, $seas[0]['id']);
        $this->assertTrue($seas[0]['allow_real_only']);
        $this->assertSame(['id', 'slug', 'name', 'warning_banner', 'allow_real_only', 'sort_order'], array_keys($seas[0]));
        $this->assertSame('测试雷区预警', $seas[1]['warning_banner']);
    }

    public function testPublishRealCanWritesRowOpParticipantAndReturnsWhitelistedView(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();

        $view = $this->createCanViaHttp($alice);

        // 出站视图白名单 + 计数显式 0（与读路径一致）+ 真身作者视图 + 共鸣状态
        $this->assertSame(
            ['id', 'sea_id', 'content', 'visibility', 'allow_comment', 'reply_count', 'like_count', 'created_at', 'author', 'liked_by_me'],
            array_keys($view),
        );
        $this->assertFalse($view['liked_by_me']);
        $this->assertSame('PUBLIC', $view['visibility']);
        $this->assertTrue($view['allow_comment']);
        $this->assertSame(0, $view['reply_count']);
        $this->assertSame(0, $view['like_count']);
        $this->assertSame('REAL', $view['author']['mode']);
        $this->assertSame($alice['id'], $view['author']['user_id']);

        // 落库：默认值与楼主身份（楼主由 author_user_id 匹配推导，无 is_op 列）
        $row = DB::table('cans')->where('id', $view['id'])->first();
        $this->assertSame('PUBLIC', $row->visibility);
        $this->assertSame(1, (int) $row->sea_id);
        $this->assertSame(0, (int) $row->reply_count);
        $op = $this->opParticipant($view['id'], $alice['id']);
        $this->assertSame('REAL', $op->identity_mode);
        $this->assertNull($op->persona_id);
        $this->assertSame($this->expectedScopedToken($view['id'], $alice['id']), $op->scoped_token);
        $this->assertSame(16, strlen($op->scoped_token));
    }

    public function testPublishPersonaCanAnonymizesAuthor(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $persona = $this->personas->create($alice['id'], '雾中分身', 'av-1', '迷茫');

        $view = $this->createCanViaHttp($alice, ['identity_mode' => 'PERSONA', 'persona_id' => $persona['id']]);

        // 分身作者六字段白名单：绝不出现真实 user_id / 昵称 / persona_id
        $author = $view['author'];
        $this->assertSame(['mode', 'scoped_token', 'display_name', 'avatar_code', 'mood_tag', 'is_op'], array_keys($author));
        $this->assertSame('PERSONA', $author['mode']);
        $this->assertTrue($author['is_op']);
        $this->assertSame($this->expectedScopedToken($view['id'], $alice['id']), $author['scoped_token']);
        $this->assertSame('雾中分身', $author['display_name']);
        $this->assertStringNotContainsString($alice['id'], json_encode($view), 'PERSONA 视图不得泄露真实 user_id');
        $this->assertStringNotContainsString($persona['id'], json_encode($view), 'PERSONA 视图不得泄露 persona_id');

        $op = $this->opParticipant($view['id'], $alice['id']);
        $this->assertSame('PERSONA', $op->identity_mode);
        $this->assertSame($persona['id'], $op->persona_id);
    }

    public function testIdentityAndSeaGuardrailsOnPublish(): void
    {
        $this->makeSea(1);
        $this->makeSea(4, ['allow_real_only' => true, 'sort_order' => 40]);
        $alice = $this->makeCanUser();
        $persona = $this->personas->create($alice['id'], '分身', null, null);
        $payload = static fn (array $overrides): array => array_merge(['sea_id' => 1, 'content' => 'x', 'identity_mode' => 'REAL'], $overrides);

        // REAL 带分身 400；分身带守护标识 400；仅真身海发分身 400；分身缺 persona_id 400
        $this->assertPostError($alice, $payload(['identity_mode' => 'REAL', 'persona_id' => $persona['id']]), ErrorCode::INVALID_PARAM, 400, 'REAL 带分身');
        $this->assertPostError($alice, $payload(['identity_mode' => 'PERSONA', 'persona_id' => $persona['id'], 'show_guardian' => true]), ErrorCode::INVALID_PARAM, 400, '分身带守护');
        $this->assertPostError($alice, $payload(['sea_id' => 4, 'identity_mode' => 'PERSONA', 'persona_id' => $persona['id']]), ErrorCode::INVALID_PARAM, 400, '仅真身海');
        $this->assertPostError($alice, $payload(['identity_mode' => 'PERSONA']), ErrorCode::INVALID_PARAM, 400, '缺 persona_id');

        // 他人 / 未知分身 404
        $this->assertPostError($alice, $payload(['identity_mode' => 'PERSONA', 'persona_id' => UuidV7::generate()]), ErrorCode::PERSONA_NOT_FOUND, 404, '未知分身');
        $other = $this->makeCanUser();
        $foreignPersona = $this->personas->create($other['id'], '别人的分身', null, null);
        $this->assertPostError($alice, $payload(['identity_mode' => 'PERSONA', 'persona_id' => $foreignPersona['id']]), ErrorCode::PERSONA_NOT_FOUND, 404, '他人分身');

        // 已删除分身不能再用于新发言；软删前的历史内容仍渲染原资料
        $oldCan = $this->createCanViaHttp($alice, ['identity_mode' => 'PERSONA', 'persona_id' => $persona['id']]);
        $this->personas->delete($alice['id'], $persona['id']);
        $this->assertPostError($alice, $payload(['identity_mode' => 'PERSONA', 'persona_id' => $persona['id']]), ErrorCode::PERSONA_NOT_FOUND, 404, '已删除分身');
        $detail = $this->kernel()->request('GET', '/v1/cans/' . $oldCan['id'], ['token' => $alice['token']]);
        $this->assertSame(200, $detail->status());
        $this->assertSame('分身', $detail->json()['data']['author']['display_name'], '软删分身历史内容仍展示');
    }

    public function testContentBoundariesAndStrictJsonReject(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $payload = static fn (array $overrides): array => array_merge(['sea_id' => 1, 'content' => 'x', 'identity_mode' => 'REAL'], $overrides);

        // 2000 可见字符放行、保留换行；2001 拒绝
        $long = str_repeat('雾', 1000) . "\n" . str_repeat('港', 998) . '。';
        $this->assertSame(2000, mb_strlen($long));
        $view = $this->createCanViaHttp($alice, ['content' => $long]);
        $this->assertSame($long, $view['content'], '正文换行与内容原样保留');
        $this->assertPostError($alice, $payload(['content' => $long . '一']), ErrorCode::INVALID_PARAM, 400, '2001 字符');

        // 敏感词 400 CONTENT_BLOCKED（真实 DFA 初筛，文案不回显命中词）
        $this->assertPostError($alice, $payload(['content' => '办理办证刻章']), ErrorCode::CONTENT_BLOCKED, 400, '敏感词');

        // 严格边界：非法 sea_id（含 SMALLINT 越界）、未知字段、非法可见性、非法身份模式
        $invalids = [
            'sea_id string' => $payload(['sea_id' => '1']),
            'sea_id float' => $payload(['sea_id' => 1.5]),
            'sea_id zero' => $payload(['sea_id' => 0]),
            'sea_id beyond smallint' => $payload(['sea_id' => 32768]),
            'unknown field' => array_merge($payload([]), ['user_id' => UuidV7::generate()]),
            'visibility shadow' => $payload(['visibility' => 'SHADOW_HIDDEN']),
            'bad mode' => $payload(['identity_mode' => 'ANON']),
        ];
        foreach ($invalids as $label => $body) {
            $this->assertPostError($alice, $body, ErrorCode::INVALID_PARAM, 400, $label);
        }

        // 不存在的海 404（先清限流桶：前面的 400 校验失败也计数，窗口内容易到 10 次上限）
        $this->flushCanRateLimits([$alice['id']]);
        $this->assertPostError($alice, $payload(['sea_id' => 2]), ErrorCode::NOT_FOUND, 404, '海不存在');
    }

    public function testMutedAndBannedUsersCannotPublish(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        DB::table('users')->where('id', $alice['id'])->update(['status' => 2]);
        $this->assertPostError($alice, ['sea_id' => 1, 'content' => 'x', 'identity_mode' => 'REAL'], ErrorCode::FORBIDDEN, 403, '禁言');

        DB::table('users')->where('id', $alice['id'])->update(['status' => 3]);
        $this->assertPostError($alice, ['sea_id' => 1, 'content' => 'x', 'identity_mode' => 'REAL'], ErrorCode::ACCOUNT_BANNED, 403, '封禁');
        $this->assertSame(0, (int) DB::table('cans')->count());
    }

    public function testPublishIsRateLimitedPerUser(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $this->flushCanRateLimits([$alice['id']]);
        $limit = (int) config('can.rate_limit.can.limit');
        $this->assertSame(10, $limit);

        for ($i = 0; $i < $limit; $i++) {
            $this->createCanViaHttp($alice, ['content' => $this->contentSeed($i)]);
        }
        $response = $this->kernel()->request('POST', '/v1/cans', [
            'token' => $alice['token'], 'remoteIp' => '198.18.99.7',
            'json' => ['sea_id' => 1, 'content' => '超限', 'identity_mode' => 'REAL'],
        ]);
        $this->assertSame(429, $response->status());
        $this->assertSame(ErrorCode::RATE_LIMITED, $response->json()['code']);
    }

    public function testListPaginationIsKeysetOrderedAndClamped(): void
    {
        $this->makeSea(1);
        $this->makeSea(2);
        $alice = $this->makeCanUser();
        $other = $this->makeCanUser();

        // sea 1 里放 25 个 alice 的罐头，sea 2 放 1 个（不得混入 sea 1 的分页）；批量发布中途清限流桶
        $this->flushCanRateLimits([$alice['id'], $other['id']]);
        $ids = [];
        for ($i = 0; $i < 25; $i++) {
            if ($i > 0 && $i % 8 === 0) {
                $this->flushCanRateLimits([$alice['id']]);
            }
            $ids[] = $this->createCanViaHttp($alice, ['content' => $this->contentSeed($i)])['id'];
        }
        $this->flushCanRateLimits([$alice['id']]);
        $this->createCanViaHttp($alice, ['sea_id' => 2, 'content' => '别的海']);

        $first = $this->listViaHttp($other, 1, 20, null);
        $this->assertCount(20, $first['items']);
        $this->assertIsString($first['next_cursor']);
        $this->assertSame($ids[24], $first['items'][0]['id'], '从新到旧');
        $this->assertSame($ids[5], $first['items'][19]['id']);

        $second = $this->listViaHttp($other, 1, 20, $first['next_cursor']);
        $this->assertCount(5, $second['items']);
        $this->assertNull($second['next_cursor'], '翻完即无下一页');
        $this->assertSame([], array_intersect(array_column($first['items'], 'id'), array_column($second['items'], 'id')), '无重叠');
        $this->assertSame($ids[4], $second['items'][0]['id']);

        // limit 收敛：0 → 1、100 → 50；非法 limit 统一 400
        $this->assertCount(1, $this->listViaHttp($other, 1, 0, null)['items']);
        $this->assertCount(25, $this->listViaHttp($other, 1, 100, null)['items']);
        $kernel = $this->kernel();
        foreach (['limit=abc', 'limit=1.5'] as $query) {
            $response = $kernel->request('GET', "/v1/cans?sea_id=1&$query", ['token' => $other['token']]);
            $this->assertSame(400, $response->status(), $query);
            $this->assertSame(ErrorCode::INVALID_PARAM, $response->json()['code']);
        }

        // 游标跨海复用一律 400（域绑定）
        $this->assertListError($other, "sea_id=2&limit=20&cursor={$first['next_cursor']}", ErrorCode::INVALID_PARAM, 400, '跨海游标');
        // 恶意假日期游标 400（DateTimeImmutable 归一化陷阱）
        $fakeDate = base64_encode(json_encode(['t' => '2026-02-31T00:00:00Z', 'id' => UuidV7::generate(), 's' => '1']));
        $this->assertListError($other, "sea_id=1&limit=20&cursor=$fakeDate", ErrorCode::INVALID_PARAM, 400, '假日期游标');
        // PHP 接受而 PG 拒绝的大偏移（>±14:00）必须 400，不得透传
        $bigOffset = base64_encode(json_encode(['t' => '2026-12-02T00:00:00+16:00', 'id' => UuidV7::generate(), 's' => '1']));
        $this->assertListError($other, "sea_id=1&limit=20&cursor=$bigOffset", ErrorCode::INVALID_PARAM, 400, '大偏移游标');
    }

    /** 游标年份边界：PHP 接受 year 0 而 PG 报 out of range；合法 0001 + 正偏移逆推也会落回 UTC 年 0 */
    public function testCursorRejectsYearZeroAfterUtcConversion(): void
    {
        $alice = $this->makeCanUser();
        $this->makeSea(1);
        $kernel = $this->kernel();

        // 直接 year 0
        $yearZero = base64_encode(json_encode(['t' => '0000-01-01T00:00:00Z', 'id' => UuidV7::generate(), 's' => '1']));
        $this->assertListError($alice, "sea_id=1&limit=20&cursor=$yearZero", ErrorCode::INVALID_PARAM, 400, 'year 0');
        // 合法 0001 + 正偏移逆推：UTC 换算后同样落回 year 0，必须拦截
        $inverse = base64_encode(json_encode(['t' => '0001-01-01T00:00:00+01:00', 'id' => UuidV7::generate(), 's' => '1']));
        $this->assertListError($alice, "sea_id=1&limit=20&cursor=$inverse", ErrorCode::INVALID_PARAM, 400, 'UTC 逆推 year 0');

        // 合法下界（UTC 年 1）正常解析为空页
        $floor = base64_encode(json_encode(['t' => '0001-01-02T00:00:00Z', 'id' => UuidV7::generate(), 's' => '1']));
        $response = $kernel->request('GET', "/v1/cans?sea_id=1&limit=20&cursor=$floor", ['token' => $alice['token']]);
        $this->assertSame(200, $response->status(), $response->rawBody());
        $this->assertSame([], $response->json()['data']['items']);
    }

    public function testVisibilityMatrixAndBlockFilteringOnListAndDetail(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $carol = $this->makeCanUser();
        $this->flushCanRateLimits([$alice['id']]);

        $public = $this->createCanViaHttp($alice)['id'];
        $private = $this->createCanViaHttp($alice, ['visibility' => 'PRIVATE'])['id'];
        $hidden = $this->createCanViaHttp($alice)['id'];
        $this->setVisibility($hidden, 'SHADOW_HIDDEN');

        $kernel = $this->kernel();
        // PRIVATE / SHADOW_HIDDEN 仅本人；SHADOW_HIDDEN 出站映射 PUBLIC
        foreach ([
            [$alice, $private, 200, 'PRIVATE'],
            [$bob, $private, 404, null],
            [$alice, $hidden, 200, 'PUBLIC'],
            [$bob, $hidden, 404, null],
        ] as [$viewer, $canId, $status, $visibility]) {
            $response = $kernel->request('GET', "/v1/cans/$canId", ['token' => $viewer['token']]);
            $this->assertSame($status, $response->status(), "GET $canId by {$viewer['id']}");
            if ($visibility !== null) {
                $this->assertSame($visibility, $response->json()['data']['visibility']);
            } else {
                $this->assertSame(ErrorCode::CAN_NOT_FOUND, $response->json()['code']);
            }
        }

        // 列表：alice 自己看得到 PRIVATE / SHADOW_HIDDEN；bob 只看得到 PUBLIC
        $aliceList = $this->listViaHttp($alice, 1, 20, null);
        $this->assertSame([$hidden, $private, $public], array_column($aliceList['items'], 'id'), '自己的列表含非公开罐头，visibility 已映射');
        $bobList = $this->listViaHttp($bob, 1, 20, null);
        $this->assertSame([$public], array_column($bobList['items'], 'id'));

        // 双向拉黑在库侧过滤：carol 拉黑 alice 后，carol 的列表与详情都看不到 alice
        $this->blocks->blockUsersInternal($carol['id'], $alice['id'], 'CAN', '一条罐头');
        $this->assertSame([], $this->listViaHttp($carol, 1, 20, null)['items'], '拉黑后 alice 的罐头从 carol 的列表消失');
        $this->assertSame(404, $kernel->request('GET', "/v1/cans/$public", ['token' => $carol['token']])->status());
        // alice 自己的视角不受影响（仍看到自己的 3 条）
        $this->assertCount(3, $this->listViaHttp($alice, 1, 20, null)['items']);
    }

    public function testDeleteIsAuthorOnlyIdempotentAndHidesEverywhere(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $canId = $this->createCanViaHttp($alice)['id'];
        $kernel = $this->kernel();

        // 非作者 404（即使 PUBLIC 可见）；作者 204；重复删除仍 204；删除后所有读路径 404
        $this->assertSame(404, $kernel->request('DELETE', "/v1/cans/$canId", ['token' => $bob['token']])->status());
        $this->assertSame(204, $kernel->request('DELETE', "/v1/cans/$canId", ['token' => $alice['token']])->status());
        $this->assertSame(204, $kernel->request('DELETE', "/v1/cans/$canId", ['token' => $alice['token']])->status(), '重复删除幂等 204');
        $this->assertSame('DELETED', DB::table('cans')->where('id', $canId)->value('visibility'), '软删除保留行');
        $this->assertSame(404, $kernel->request('GET', "/v1/cans/$canId", ['token' => $alice['token']])->status());
        $this->assertSame([], $this->listViaHttp($alice, 1, 20, null)['items'], '列表不再包含已删除罐头');

        // 非法 UUID / 不存在的罐头：路由与查询 UUID 归一化，统一 404 CAN_NOT_FOUND
        foreach (['not-a-uuid', UuidV7::generate(), strtoupper(UuidV7::generate())] as $invalid) {
            $response = $kernel->request('GET', "/v1/cans/$invalid", ['token' => $alice['token']]);
            $this->assertSame(404, $response->status(), (string) $invalid);
            $this->assertSame(ErrorCode::CAN_NOT_FOUND, $response->json()['code']);
        }
    }

    public function testUppercaseRouteUuidIsNormalizedOnReadAndDelete(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser();
        $canId = $this->createCanViaHttp($alice)['id'];
        $kernel = $this->kernel();

        $detail = $kernel->request('GET', '/v1/cans/' . strtoupper($canId), ['token' => $alice['token']]);
        $this->assertSame(200, $detail->status(), '大写 UUID 路由归一化读详情');
        $this->assertSame(204, $kernel->request('DELETE', '/v1/cans/' . strtoupper($canId), ['token' => $alice['token']])->status());
    }

    /** @return array{items: list<array>, next_cursor: ?string} */
    private function listViaHttp(array $viewer, int $seaId, int $limit, ?string $cursor): array
    {
        $query = "sea_id=$seaId&limit=$limit" . ($cursor !== null ? "&cursor=$cursor" : '');
        $response = $this->kernel()->request('GET', "/v1/cans?$query", ['token' => $viewer['token']]);
        $this->assertSame(200, $response->status(), $response->rawBody());

        return $response->json()['data'];
    }

    /** POST 错误信封断言：统一 400 / 404 / 403 / 429 时走全局异常处理器的 code / status */
    protected function assertPostError(array $viewer, array $payload, int $code, int $httpStatus, string $message): void
    {
        $response = $this->kernel()->request('POST', '/v1/cans', [
            'token' => $viewer['token'],
            'remoteIp' => '198.18.99.7',
            'json' => $payload,
        ]);
        $this->assertSame($httpStatus, $response->status(), "$message: " . $response->rawBody());
        $this->assertSame($code, $response->json()['code'], $message);
    }

    /** GET 列表错误信封断言 */
    protected function assertListError(array $viewer, string $query, int $code, int $httpStatus, string $message): void
    {
        $response = $this->kernel()->request('GET', "/v1/cans?$query", ['token' => $viewer['token']]);
        $this->assertSame($httpStatus, $response->status(), "$message: " . $response->rawBody());
        $this->assertSame($code, $response->json()['code'], $message);
    }
}
