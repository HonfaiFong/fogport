<?php

namespace tests\Feature\Identity;

use JsonException;
use Random\RandomException;
use Throwable;
use app\exception\ErrorCode;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use app\Modules\Identity\Service\TicketStore;
use app\support\UuidV7;
use Illuminate\Support\Facades\DB;
use support\Container;
use tests\Support\HttpKernel;
use tests\Support\HttpResponse;
use tests\Support\IdentityTestApp;
use tests\Support\InterceptLogs;

/**
 * 真实路由边界：config / 路由 / 中间件 / 控制器 / 异常处理全部按生产装配分发（进程内，不启动 Worker）。
 * 请求对象的缓存复用逻辑与 Workerman 一致，所以能测出跨请求的状态残留。
 */
final class HttpBoundaryTest extends IdentityTestCase
{
    /** 限流计数在 Redis 里保留 60 秒：每个请求用一个进程内唯一、跨运行也不重复的对端 IP */
    private int $ipSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        HttpKernel::boot();
    }

    /** @throws Throwable */
    public function testUnauthenticatedOrMalformedTokensAreRejectedByRealMiddlewareChain(): void
    {
        $kernel = HttpKernel::boot();
        $requests = [
            [],
            ['headers' => ['Authorization' => 'Bearer not-a-jwt']],
            ['headers' => ['Authorization' => 'Basic dXNlcjpwYXNz']],
        ];

        foreach ($requests as $options) {
            $response = $kernel->request('GET', '/v1/me', $options);
            $this->assertSame(401, $response->status(), json_encode($options));
            $this->assertSame(ErrorCode::UNAUTHORIZED, $response->json()['code']);
            $this->assertSame(['code', 'message', 'trace_id', 'data'], array_keys($response->json()));
            $this->assertSame($response->headers()['x-trace-id'], $response->json()['trace_id']);
        }
    }

    /** @throws Throwable */
    public function testUnknownRouteReturnsUnified404EnvelopeWithoutLeakingInternals(): void
    {
        $response = HttpKernel::boot()->request('GET', '/v1/nope', ['headers' => ['Accept' => 'application/json']]);

        $this->assertSame(404, $response->status());
        $this->assertSame(ErrorCode::NOT_FOUND, $response->json()['code']);
        $this->assertSame('资源不存在', $response->json()['message']);
        $this->assertNotSame('', $response->json()['trace_id']);
        $this->assertSame($response->json()['trace_id'], $response->headers()['x-trace-id']);
    }

    /** @throws RandomException|Throwable */
    public function testRequestBodyMustBeAStrictJsonObject(): void
    {
        $kernel = HttpKernel::boot();
        // 每个请求换一个对端 IP，避免触发限流干扰
        $challenge = fn (array $options): HttpResponse => $kernel->request('POST', '/v1/auth/social/challenges', ['remoteIp' => $this->nextIp()] + $options);

        $invalid = [
            'broken json' => ['rawBody' => '{bad json'],
            'json null' => ['rawBody' => 'null'],
            'json list' => ['rawBody' => '[{"provider":"wechat","purpose":"login"}]'],
            'empty list' => ['rawBody' => '[]'],
            'json string' => ['rawBody' => '"provider"'],
            'empty body' => ['rawBody' => ''],
            'no content type' => ['rawBody' => '{}', 'headers' => ['Content-Type' => null]],
            'form encoded' => ['contentType' => 'application/x-www-form-urlencoded', 'rawBody' => 'provider=wechat&purpose=login'],
            'text content type' => ['contentType' => 'text/plain', 'rawBody' => '{"provider":"wechat","purpose":"login"}'],
        ];
        foreach ($invalid as $label => $options) {
            $response = $challenge($options);
            $this->assertSame(400, $response->status(), $label);
            $this->assertSame(ErrorCode::INVALID_PARAM, $response->json()['code'], $label);
        }

        [$userId, $tokens] = $this->createSession();
        $patch = fn (array $options): HttpResponse => $kernel->request('PATCH', '/v1/me', ['token' => $tokens->accessToken] + $options);
        foreach (['broken json' => ['rawBody' => '{bad json'], 'empty list' => ['rawBody' => '[]'], 'form' => ['contentType' => 'application/x-www-form-urlencoded', 'rawBody' => 'nickname=hacker']] as $label => $options) {
            $this->assertSame(400, $patch($options)->status(), "PATCH /me 的非法请求体必须是 400 而不是被当成空补丁：$label");
        }
        $this->assertSame('雾港用户', DB::table('users')->where('id', $userId)->value('nickname'), '非法请求体不能改动资料');

        // 合法的空对象可接受（无改动）；带 charset 参数与 +json 的媒体类型同样可接受
        $response = $patch(['rawBody' => '{}']);
        $this->assertSame(200, $response->status());
        $this->assertSame('雾港用户', $response->json()['data']['nickname']);
        $response = $patch(['contentType' => 'application/json; charset=utf-8', 'rawBody' => '{"nickname":"新昵称"}']);
        $this->assertSame(200, $response->status());
        $this->assertSame('新昵称', $response->json()['data']['nickname']);
        $response = $patch(['contentType' => 'application/merge-patch+json', 'rawBody' => '{"bio":"你好"}']);
        $this->assertSame(200, $response->status());
        $this->assertSame('你好', $response->json()['data']['bio']);
    }

    /** @throws JsonException|RandomException|Throwable */
    public function testRegisterReturns201ForNewAccountAnd200WhenReusingConcurrentlyCreatedAccount(): void
    {
        $identity = ['provider' => 'wechat', 'app_id' => 'stub-app-wechat', 'openid' => 'o-duplicated'];
        $register = fn (): HttpResponse => HttpKernel::boot()->request('POST', '/v1/auth/register', [
            'remoteIp' => $this->nextIp(),
            'json' => ['registration_ticket' => $this->tickets->issue(TicketStore::KIND_REGISTER, $identity), 'terms_version' => '1.0', 'privacy_version' => '1.0'],
        ]);

        $created = $register();
        $this->assertSame(201, $created->status(), '新建账号返回 201');
        $this->assertSame(ErrorCode::SUCCESS, $created->json()['code']);
        $profile = $created->json()['data']['user'];
        $this->assertSame(['id', 'nickname', 'avatar_url', 'bio', 'gender', 'created_at'], array_keys($profile));
        $this->assertNull($profile['avatar_url']);
        $userId = $profile['id'];
        $firstToken = $created->json()['data']['access_token'];

        $fetched = HttpKernel::boot()->request('GET', '/v1/me', ['token' => $firstToken]);
        $this->assertSame(200, $fetched->status());
        $this->assertSame($profile, $fetched->json()['data']);

        // 账号资料随后被本人修改；另一端拿着同一身份的另一张注册票据再来，必须复用账号而不是覆盖资料或报 409
        $renamed = HttpKernel::boot()->request('PATCH', '/v1/me', ['token' => $firstToken, 'json' => ['nickname' => '改过的昵称']]);
        $this->assertSame(200, $renamed->status());
        $this->assertSame(array_replace($profile, ['nickname' => '改过的昵称']), $renamed->json()['data']);

        $reused = $register();
        $this->assertSame(200, $reused->status(), '复用已建立的账号返回 200');
        $this->assertSame($userId, $reused->json()['data']['user']['id']);
        $this->assertSame('改过的昵称', $reused->json()['data']['user']['nickname'], '复用不能覆盖已有资料');

        $identities = HttpKernel::boot()->request('GET', '/v1/me/identities', ['token' => $firstToken]);
        $this->assertSame(['provider', 'linked_at'], array_keys($identities->json()['data']['identities'][0]));
        $this->assertSame(1, self::rowCount('users'));
        $this->assertSame(2, self::rowCount('user_refresh_tokens'));
    }

    /** @throws RandomException|Throwable */
    public function testRevokedSessionCannotObtainBindOrReauthChallengeFromCachedRequest(): void
    {
        $kernel = HttpKernel::boot();

        foreach ([TicketStore::PURPOSE_BIND, TicketStore::PURPOSE_REAUTH] as $purpose) {
            [$userId, $tokens] = $this->createSession();
            $bearer = $tokens->accessToken;
            $request = ['remoteIp' => $this->nextIp(), 'token' => $bearer, 'json' => ['provider' => 'wechat', 'purpose' => $purpose]];
            $this->assertSame(200, $kernel->request('POST', '/v1/auth/social/challenges', $request)->status(), "$purpose 挑战首次签发成功");

            // 会话被全端退出；随后一模一样的请求报文再次到达（Workerman 会复用缓存里的请求对象）
            $this->tokens->revokeAll($userId);
            $response = $kernel->request('POST', '/v1/auth/social/challenges', $request);
            $this->assertSame(401, $response->status(), "{$purpose}：撤销后的相同请求不能拿到挑战");
            $this->assertSame(ErrorCode::UNAUTHORIZED, $response->json()['code']);
        }

        // 匿名用途：撤销后的相同请求按匿名处理，签发的挑战必须只是登录用途
        [$userId, $tokens] = $this->createSession();
        $bearer = $tokens->accessToken;
        $request = ['remoteIp' => $this->nextIp(), 'token' => $bearer, 'json' => ['provider' => 'wechat', 'purpose' => 'login']];
        $this->assertSame(200, $kernel->request('POST', '/v1/auth/social/challenges', $request)->status());
        $this->tokens->revokeAll($userId);
        $response = $kernel->request('POST', '/v1/auth/social/challenges', $request);
        $this->assertSame(200, $response->status());
        $this->assertBusinessError(
            fn () => $this->tickets->consumeChallenge($response->json()['data']['challenge'], TicketStore::PURPOSE_BIND, 'wechat', $userId, $this->sidOf(['access_token' => $bearer])),
            ErrorCode::SOCIAL_CHALLENGE_INVALID, 400, '撤销后签发的挑战不能当作绑定用途使用',
        );
    }

    /** @throws Throwable */
    public function testReauthEndpointRequiresBindOrDeleteAction(): void
    {
        $kernel = HttpKernel::boot();
        [, $tokens] = $this->createSession();
        $post = fn (array $json): HttpResponse => $kernel->request('POST', '/v1/auth/reauth/wechat', ['token' => $tokens->accessToken, 'json' => $json]);

        foreach ([['challenge' => 'x', 'code' => 'c'], ['challenge' => 'x', 'code' => 'c', 'action' => 'login'], ['challenge' => 'x', 'code' => 'c', 'action' => '']] as $json) {
            $response = $post($json);
            $this->assertSame(400, $response->status(), json_encode($json));
            $this->assertSame(ErrorCode::INVALID_PARAM, $response->json()['code'], json_encode($json));
        }
        $this->assertSame(400, $post(['challenge' => 'x', 'code' => 'c', 'action' => 'bind', 'openid' => 'o-forged'])->status(), '越权字段被拒');

        // action 合法但挑战无效：在调用上游之前就被拒绝
        $response = $post(['challenge' => self::randomNonce(), 'code' => 'c', 'action' => TicketStore::ACTION_DELETE]);
        $this->assertSame(400, $response->status());
        $this->assertSame(ErrorCode::SOCIAL_CHALLENGE_INVALID, $response->json()['code']);
        $this->assertSame([], $this->providers['wechat']->verified, '挑战无效时不能调用上游');
    }

    /** @throws Throwable */
    public function testDeletionRequestEndpointValidatesDynamicWhitelistBeforeTicketConsumption(): void
    {
        $kernel = HttpKernel::boot();
        $post = fn (array $json): HttpResponse => $kernel->request('POST', '/v1/auth/deletion/requests', ['remoteIp' => $this->nextIp(), 'json' => $json]);

        // 合法报文：provider 必须在白名单内（回归：漏声明 provider 时合法请求被当越权字段拒绝，接口 100% 不可用）。
        // 挑战必无效 → 抵达票据消费报 SOCIAL_CHALLENGE_INVALID，证明控制器校验已放行
        $wechat = $post(['provider' => 'wechat', 'challenge' => self::randomNonce(), 'code' => 'c']);
        $this->assertSame(400, $wechat->status(), $wechat->rawBody());
        $this->assertSame(ErrorCode::SOCIAL_CHALLENGE_INVALID, $wechat->json()['code']);

        // QQ 的凭据字段是 access_token：动态装配的白名单同样放行
        $qq = $post(['provider' => 'qq', 'challenge' => self::randomNonce(), 'access_token' => 't']);
        $this->assertSame(ErrorCode::SOCIAL_CHALLENGE_INVALID, $qq->json()['code']);

        // 越权字段与缺失 provider → INVALID_PARAM
        $forged = $post(['provider' => 'wechat', 'challenge' => self::randomNonce(), 'code' => 'c', 'openid' => 'o-forged']);
        $this->assertSame(ErrorCode::INVALID_PARAM, $forged->json()['code']);
        $this->assertSame(ErrorCode::INVALID_PARAM, $post(['challenge' => self::randomNonce(), 'code' => 'c'])->json()['code']);

        // provider 格式合法但不在凭据映射里 → 404 SOCIAL_PROVIDER_UNAVAILABLE
        $unknown = $post(['provider' => 'apple', 'challenge' => self::randomNonce(), 'code' => 'c']);
        $this->assertSame(404, $unknown->status());
        $this->assertSame(ErrorCode::SOCIAL_PROVIDER_UNAVAILABLE, $unknown->json()['code']);

        $this->assertSame([], $this->providers['wechat']->verified, '入口阶段不能触发上游校验');
        $this->assertSame([], $this->providers['qq']->verified);
    }

    /** @throws JsonException|Throwable */
    public function testPatchMeRejectsEmptyAndWhitespaceGenderThatWouldBypassStrictType(): void
    {
        $kernel = HttpKernel::boot();
        [$userId, $tokens] = $this->createSession();
        $patch = fn (array $json): HttpResponse => $kernel->request('PATCH', '/v1/me', ['token' => $tokens->accessToken, 'json' => $json]);

        // 回归：'' / '   ' / "\t" 在 illuminate/validation 里视同空值，曾被 nullable 字段整体跳过，
        // 空串一路打到 PostgreSQL SMALLINT 列报 500。必须被严格类型规则拒绝为 400 INVALID_PARAM
        foreach ([['gender' => ''], ['gender' => '   '], ['gender' => "\t"]] as $invalid) {
            $response = $patch($invalid);
            $this->assertSame(400, $response->status(), json_encode($invalid, JSON_THROW_ON_ERROR));
            $this->assertSame(ErrorCode::INVALID_PARAM, $response->json()['code'], json_encode($invalid, JSON_THROW_ON_ERROR));
        }
        $this->assertNull(DB::table('users')->where('id', $userId)->value('gender'), '被拒绝的请求不能改动资料');

        // 显式 null（清空语义）与合法原生整数不受牵连
        $this->assertSame(200, $patch(['gender' => null])->status());
        $this->assertSame(200, $patch(['gender' => 1])->status());
        $this->assertSame(1, DB::table('users')->where('id', $userId)->value('gender'));
    }

    /** @throws Throwable */
    public function testRateLimitKeyedByRemoteIpUnlessPeerIsTrustedProxy(): void
    {
        $kernel = HttpKernel::boot();
        // 固定 IP 的计数可能残留自一分钟内的上一次运行，先清掉这几个桶
        $buckets = ['198.51.100.1', '198.51.100.2', '203.0.113.99', '192.0.2.10', '192.0.2.11'];
        IdentityTestApp::redis()->command('del', array_map(fn (string $ip): string => "rl:sliding:auth:challenge:ip:$ip", $buckets));

        $challenge = function (string $remoteIp, ?string $forwardedFor = null) use ($kernel): HttpResponse {
            $options = ['remoteIp' => $remoteIp, 'json' => ['provider' => 'wechat', 'purpose' => 'login']];
            if ($forwardedFor !== null) {
                $options['headers'] = ['X-Forwarded-For' => $forwardedFor];
            }

            return $kernel->request('POST', '/v1/auth/social/challenges', $options);
        };

        // 限流阈值取自真实 config/identity.php（默认 30 次 / 分钟），测试按配置值发满再越限一次
        $limit = (int) config('identity.rate_limit.challenge.limit');
        $statuses = fn (string $remoteIp, ?string $forwardedFor = null): array =>
            array_map(fn () => $challenge($remoteIp, $forwardedFor)->status(), range(1, $limit + 1));
        $expected = [...array_fill(0, $limit, 200), 429];

        // 未受信的对端：只按连接 IP 计数，伪造 X-Forwarded-For 不能换桶
        $this->assertSame($expected, $statuses('198.51.100.1'));
        $this->assertSame(429, $challenge('198.51.100.1', '192.0.2.77')->status(), '未受信对端的转发头不能用来绕过限流');
        $this->assertSame(200, $challenge('198.51.100.2')->status(), '不同对端 IP 各自计数');

        // 受信代理（203.0.113.99，测试内核里通过 IDENTITY_TRUSTED_PROXIES 配置）：按它写入 X-Forwarded-For 的客户端 IP 计数
        $this->assertSame($expected, $statuses('203.0.113.99', '192.0.2.10'));
        $this->assertSame(200, $challenge('203.0.113.99', '192.0.2.11')->status(), '受信代理后面的不同客户端各自计数');
        $this->assertSame(200, $challenge('203.0.113.99', 'not-an-ip')->status(), '非法的转发地址退回按代理自身计数');
    }

    /** @throws JsonException|Throwable */
    public function testUnexpectedErrorsDoNotLeakInternalsWhenDebugIsOff(): void
    {
        $this->assertFalse(config('app.debug'), '测试内核按生产姿态以 APP_DEBUG=false 运行');

        // 票据载荷缺少 openid，违反服务内部契约，属于未预期异常
        $ticket = $this->tickets->issue(TicketStore::KIND_REGISTER, ['provider' => 'wechat', 'app_id' => 'x']);
        $response = HttpKernel::boot()->request('POST', '/v1/auth/register', [
            'json' => ['registration_ticket' => $ticket, 'terms_version' => '1.0', 'privacy_version' => '1.0'],
        ]);

        $this->assertSame(500, $response->status());
        $this->assertSame(ErrorCode::INTERNAL_ERROR, $response->json()['code']);
        $this->assertSame('服务器内部错误，请稍后重试', $response->json()['message']);
        foreach (['SQLSTATE', 'user_social_identities', 'openid', 'null value', 'Exception', '/app/'] as $internal) {
            $this->assertStringNotContainsString($internal, $response->rawBody(), "兜底错误不能带出 $internal");
        }
        $this->assertNotSame('', $response->json()['trace_id'], '仍然带 trace_id 供排查');
        $this->assertStringContainsString('Unhandled exception', json_encode(InterceptLogs::default()->getRecords()), '完整堆栈只进日志');
    }

    /** @throws Throwable */
    public function testPersonaRoutesRequireSessionAndEnforceFieldAndOwnershipBoundaries(): void
    {
        $kernel = HttpKernel::boot();
        [, $tokens] = $this->createSession();
        [, $other] = $this->createSession();
        $request = fn (string $method, string $suffix = '', array $options = []): HttpResponse =>
            $kernel->request($method, '/v1/personas' . $suffix, $options + ['token' => $tokens->accessToken]);

        $invalidId = '/' . UuidV7::generate();
        foreach ([['GET', ''], ['POST', ''], ['PATCH', $invalidId], ['DELETE', $invalidId]] as [$method, $suffix]) {
            $response = $kernel->request($method, '/v1/personas' . $suffix);
            $this->assertSame(401, $response->status());
            $this->assertSame(ErrorCode::UNAUTHORIZED, $response->json()['code']);
        }
        foreach ([
            ['alias_name' => '分身', 'user_id' => UuidV7::generate()],
            ['alias_name' => '分身', 'is_ephemeral' => 'true'],
            ['alias_name' => '分身', 'is_ephemeral' => null],
            ['alias_name' => []],
            ['avatar_code' => 'fox'],
            ['alias_name' => '分身', 'avatar_code' => '   '],
            ['alias_name' => '分身', 'mood_tag' => " \t "],
            ['alias_name' => '分身', 'mood_tag' => ' ' . str_repeat('雾', 33) . ' '],
        ] as $invalid) {
            $response = $request('POST', '', ['json' => $invalid]);
            $this->assertSame(400, $response->status());
            $this->assertSame(ErrorCode::INVALID_PARAM, $response->json()['code']);
        }
        $this->assertSame(400, $request('POST', '', ['rawBody' => '[]'])->status());

        $created = $request('POST', '', ['json' => ['alias_name' => '港边人', 'avatar_code' => '  fox  ', 'mood_tag' => '  calm  ']]);
        $this->assertSame(201, $created->status(), $created->rawBody());
        $persona = $created->json()['data'];
        $this->assertSame('fox', $persona['avatar_code']);
        $this->assertSame('calm', $persona['mood_tag']);
        $this->assertSame(['id', 'alias_name', 'avatar_code', 'mood_tag', 'is_ephemeral', 'created_at'], array_keys($persona));
        $this->assertSame(201, $request('POST', '', ['json' => ['alias_name' => '临时', 'is_ephemeral' => true]])->status());
        $this->assertSame(['personas' => [$persona]], $request('GET')->json()['data']);
        $path = '/' . $persona['id'];

        $this->assertSame(400, $request('PATCH', $path, ['json' => ['is_ephemeral' => true]])->status());
        $this->assertSame(404, $request('PATCH', '/invalid-uuid', ['rawBody' => '{}'])->status());
        foreach (['PATCH', 'DELETE'] as $method) {
            $foreign = $request($method, $path, ['token' => $other->accessToken, 'rawBody' => '{}']);
            $this->assertSame(404, $foreign->status());
            $this->assertSame(ErrorCode::PERSONA_NOT_FOUND, $foreign->json()['code']);
        }
        foreach (['avatar_code', 'mood_tag'] as $field) {
            $invalid = $request('PATCH', $path, ['json' => [$field => '   ']]);
            $this->assertSame(400, $invalid->status());
            $this->assertSame(ErrorCode::INVALID_PARAM, $invalid->json()['code']);
        }
        $this->assertSame(['personas' => [$persona]], $request('GET')->json()['data']);
        $patched = $request('PATCH', $path, ['json' => [
            'alias_name' => '新昵称', 'avatar_code' => null, 'mood_tag' => ' ' . str_repeat('雾', 32) . ' ',
        ]]);
        $this->assertSame(200, $patched->status());
        $this->assertSame('新昵称', $patched->json()['data']['alias_name']);
        $this->assertNull($patched->json()['data']['avatar_code']);
        $this->assertSame(str_repeat('雾', 32), $patched->json()['data']['mood_tag']);
        $deleted = $request('DELETE', $path);
        $this->assertSame(204, $deleted->status());
        $this->assertSame('', $deleted->rawBody());
        $this->assertNotSame('', $deleted->headers()['x-trace-id']);
        $this->assertSame(404, $request('DELETE', $path)->status());
        $this->assertSame(['personas' => []], $request('GET')->json()['data']);
    }

    /** @throws Throwable */
    public function testPushDeviceRouteRequiresSessionAndDoesNotReturnPushToken(): void
    {
        $kernel = HttpKernel::boot();
        [$firstId, $first] = $this->createSession();
        [$secondId, $second] = $this->createSession();
        $path = '/v1/devices/push-token';
        $payload = ['platform' => 'ios', 'vendor' => 'fcm', 'push_token' => 'private-push-token', 'device_id' => 'handset'];

        $this->assertSame(401, $kernel->request('PUT', $path, ['json' => $payload])->status());
        foreach ([
            ['user_id' => $secondId] + $payload,
            ['vendor' => 'honor'] + $payload,
            ['push_token' => false] + $payload,
            ['device_id' => str_repeat('a', 129)] + $payload,
        ] as $invalid) {
            $response = $kernel->request('PUT', $path, ['token' => $first->accessToken, 'json' => $invalid]);
            $this->assertSame(400, $response->status());
            $this->assertSame(ErrorCode::INVALID_PARAM, $response->json()['code']);
        }
        $response = $kernel->request('PUT', $path, ['token' => $first->accessToken, 'json' => $payload]);
        $this->assertSame(200, $response->status(), $response->rawBody());
        $this->assertSame(['platform' => 'ios', 'vendor' => 'fcm', 'device_id' => 'handset'], $response->json()['data']);

        $newPayload = ['platform' => 'android', 'push_token' => 'new-private-token'] + $payload;
        $response = $kernel->request('PUT', $path, ['token' => $second->accessToken, 'json' => $newPayload]);
        $this->assertSame(200, $response->status());
        $this->assertStringNotContainsString('new-private-token', $response->rawBody());
        $facade = Container::get(IdentityFacadeInterface::class);
        $this->assertInstanceOf(IdentityFacadeInterface::class, $facade);
        $this->assertSame([], $facade->getPushDevices($firstId));
        $this->assertSame([[
            'platform' => 'android', 'vendor' => 'fcm', 'push_token' => 'new-private-token', 'device_id' => 'handset',
        ]], $facade->getPushDevices($secondId));

        // 刷新不改 sid，设备绑定仍可投递；退出清理当前会话设备绑定
        $refreshed = $kernel->request('POST', '/v1/auth/refresh', [
            'ip' => $this->nextIp(),
            'json' => ['refresh_token' => $second->refreshToken],
        ]);
        $this->assertSame(200, $refreshed->status(), $refreshed->rawBody());
        $this->assertCount(1, $facade->getPushDevices($secondId));

        $logout = $kernel->request('POST', '/v1/auth/logout', ['token' => $refreshed->json()['data']['access_token']]);
        $this->assertSame(200, $logout->status(), $logout->rawBody());
        $this->assertSame([], $facade->getPushDevices($secondId));
    }

    /** @throws RandomException */
    private function nextIp(): string
    {
        // 198.18.0.0/15 是基准测试专用网段，不会与真实客户端混淆
        $n = ++$this->ipSequence + random_int(0, 60000);

        return '198.18.' . (intdiv($n, 256) % 256) . '.' . ($n % 256);
    }

    /** 直接写入用户并用运行时配置签发会话，得到一个能通过真实 AuthMiddleware 的 Access Token */
    private function createSession(): array
    {
        $userId = UuidV7::generate();
        DB::table('users')->insert([
            'id' => $userId,
            'nickname' => '雾港用户',
            'terms_version' => '1.0',
            'privacy_version' => '1.0',
            'terms_accepted_at' => '2026-12-01 00:00:00+00',
            'created_at' => '2026-12-01 00:00:00+00',
        ]);

        return [$userId, HttpKernel::tokens()->issueSession($userId)];
    }

    /** @throws RandomException */
    private static function randomNonce(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
