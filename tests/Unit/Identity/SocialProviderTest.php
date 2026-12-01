<?php

namespace tests\Unit\Identity;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Identity\Social\QqProvider;
use app\Modules\Identity\Social\SocialHttpTransport;
use app\Modules\Identity\Social\SocialVerifier;
use app\Modules\Identity\Social\WechatProvider;
use app\Modules\Identity\Social\WorkermanHttpTransport;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use tests\Support\InterceptLogs;

/**
 * 微信 / QQ 上游网关：固定地址、参数组装、响应解析与错误映射。不联网，传输层用记录桩。
 */
final class SocialProviderTest extends TestCase
{
    /** 记录请求并返回预设响应的传输桩 */
    public array $requested = [];
    public ?array $response = null;
    private TestHandler $logs;

    protected function setUp(): void
    {
        $this->logs = InterceptLogs::default();
    }

    private function transport(): SocialHttpTransport
    {
        return new class ($this) implements SocialHttpTransport {
            public function __construct(private readonly SocialProviderTest $test)
            {
            }

            public function getJson(string $url, array $query): array
            {
                $this->test->requested[] = [$url, $query];

                return $this->test->response ?? throw new BusinessException(ErrorCode::SOCIAL_UPSTREAM_ERROR, '', 502);
            }
        };
    }

    public function testWechatExchangesCodeAtFixedUrlWithServerCredentials(): void
    {
        $this->response = ['access_token' => 'WX_TOKEN', 'expires_in' => 7200, 'refresh_token' => 'WX_REFRESH', 'openid' => 'oWX_OPENID', 'scope' => 'snsapi_userinfo'];

        $identity = (new WechatProvider('wx-app-id', 'wx-app-secret', $this->transport()))->verify('the-code');

        $this->assertSame('wechat', $identity->provider);
        $this->assertSame('wx-app-id', $identity->appId);
        $this->assertSame('oWX_OPENID', $identity->openid);
        $this->assertSame([
            ['https://api.weixin.qq.com/sns/oauth2/access_token', [
                'appid' => 'wx-app-id', 'secret' => 'wx-app-secret', 'code' => 'the-code', 'grant_type' => 'authorization_code',
            ]],
        ], $this->requested);
    }

    public function testWechatMapsPlatformErrorCodes(): void
    {
        $provider = new WechatProvider('wx-app-id', 'wx-app-secret', $this->transport());

        $this->response = ['errcode' => 40029, 'errmsg' => 'invalid code'];
        $this->assertError(fn () => $provider->verify('used'), ErrorCode::SOCIAL_CREDENTIAL_REJECTED, 400, '无效 code 属于客户端需重新授权');
        // 日志只留错误码，不能带出 AppSecret、code、URL 或平台原始响应
        $logged = json_encode($this->logs->getRecords());
        foreach (['wx-app-secret', 'used', 'api.weixin.qq.com', 'errmsg'] as $secret) {
            $this->assertStringNotContainsString($secret, $logged, "日志不得包含 {$secret}");
        }
        $this->assertStringContainsString('40029', $logged);

        $this->response = ['errcode' => 40163, 'errmsg' => 'code been used'];
        $this->assertError(fn () => $provider->verify('used'), ErrorCode::SOCIAL_CREDENTIAL_REJECTED, 400);

        $this->response = ['errcode' => 40013, 'errmsg' => 'invalid appid'];
        $this->assertError(fn () => $provider->verify('x'), ErrorCode::SOCIAL_UPSTREAM_ERROR, 502, '配置类错误属于上游不可用');

        $this->response = ['access_token' => 't'];
        $this->assertError(fn () => $provider->verify('x'), ErrorCode::SOCIAL_UPSTREAM_ERROR, 502, '没有 openid 的响应不能当成功');

        $this->response = null;
        $this->assertError(fn () => $provider->verify('x'), ErrorCode::SOCIAL_UPSTREAM_ERROR, 502);
    }

    public function testQqVerifiesTokenAndChecksClientIdMatchesConfiguredAppId(): void
    {
        $this->response = ['client_id' => '101234567', 'openid' => 'QQ_OPENID'];

        $identity = (new QqProvider('101234567', $this->transport()))->verify('the-access-token');

        $this->assertSame(['qq', '101234567', 'QQ_OPENID'], [$identity->provider, $identity->appId, $identity->openid]);
        $this->assertSame([
            ['https://graph.qq.com/oauth2.0/me', ['access_token' => 'the-access-token', 'fmt' => 'json']],
        ], $this->requested);

        // 签给别的应用的 token：即使平台验证通过也必须拒绝，绝不采信其中的 openid
        $this->response = ['client_id' => '999999999', 'openid' => 'QQ_OPENID'];
        $this->assertError(fn () => (new QqProvider('101234567', $this->transport()))->verify('foreign'), ErrorCode::SOCIAL_CREDENTIAL_REJECTED, 400);

        $this->response = ['error' => 100016, 'error_description' => 'access token check failed'];
        $this->assertError(fn () => (new QqProvider('101234567', $this->transport()))->verify('bad'), ErrorCode::SOCIAL_CREDENTIAL_REJECTED, 400);

        $this->response = ['client_id' => '101234567'];
        $this->assertError(fn () => (new QqProvider('101234567', $this->transport()))->verify('x'), ErrorCode::SOCIAL_UPSTREAM_ERROR, 502);
    }

    public function testVerifierOnlyExposesEnabledAndConfiguredProviders(): void
    {
        $verifier = SocialVerifier::fromConfig(['connect_timeout' => 3, 'timeout' => 5, 'providers' => [
            'wechat' => ['enabled' => true, 'app_id' => 'wx-app-id', 'secret' => 'wx-app-secret'],
            'qq' => ['enabled' => false, 'app_id' => '101234567'],
        ]]);

        $this->assertTrue($verifier->supports('wechat'));
        $this->assertFalse($verifier->supports('qq'), '保护开关关闭的平台不可用');
        $this->assertFalse($verifier->supports('apple'));
        $this->assertError(fn () => $verifier->verify('qq', 'token'), ErrorCode::SOCIAL_PROVIDER_UNAVAILABLE, 404);
    }

    public function testVerifierFailsFastOnBrokenProviderConfig(): void
    {
        $base = ['connect_timeout' => 3, 'timeout' => 5];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('secret');
        SocialVerifier::fromConfig($base + ['providers' => ['wechat' => ['enabled' => true, 'app_id' => 'wx-app-id']]]);
    }

    public function testVerifierFailsFastOnUnknownProviderName(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('不是支持的平台');
        SocialVerifier::fromConfig(['connect_timeout' => 3, 'timeout' => 5, 'providers' => ['apple' => ['enabled' => true, 'app_id' => 'x']]]);
    }

    public function testTransportEnforcesTlsVerificationAndExplicitTimeouts(): void
    {
        $options = (new WorkermanHttpTransport(3, 5))->clientOptions();

        $this->assertSame(3, $options['connect_timeout']);
        $this->assertSame(5, $options['timeout']);
        // 官方客户端默认关闭证书校验，这里必须显式覆盖
        $this->assertTrue($options['context']['ssl']['verify_peer']);
        $this->assertTrue($options['context']['ssl']['verify_peer_name']);
        $this->assertFalse($options['context']['ssl']['allow_self_signed']);
    }

    private function assertError(callable $callback, int $code, int $httpStatus, string $message = ''): void
    {
        try {
            $callback();
        } catch (BusinessException $e) {
            $this->assertSame($code, $e->getCode(), $message);
            $this->assertSame($httpStatus, $e->getHttpStatus(), $message);

            return;
        }
        $this->fail($message ?: '期望抛出 BusinessException');
    }
}
