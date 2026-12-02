<?php

namespace app\Modules\Identity\Social;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Identity\Model\UserSocialIdentity;
use RuntimeException;

/**
 * 第三方身份校验入口：按平台名分发到对应的 Provider。
 *
 * 只装配配置里已打开开关且凭据齐全的平台；平台 AppID 完全来自服务端配置。
 * 实例只持有不可变的配置与传输对象，不含任何请求态。
 */
final readonly class SocialVerifier
{
    public function __construct(private array $providers)
    {
    }

    /**
     * @param array $config config('identity.social')
     */
    public static function fromConfig(array $config): self
    {
        $transport = new WorkermanHttpTransport(
            (int) $config['connect_timeout'],
            (int) $config['timeout'],
            (int) ($config['max_conn_per_addr'] ?? WorkermanHttpTransport::DEFAULT_MAX_CONN_PER_ADDR),
        );

        $providers = [];
        foreach ($config['providers'] as $name => $provider) {
            // 保护开关：未完成真机验收的平台保持关闭；关闭或未填 AppID 的平台对外表现为「不可用」
            if (empty($provider['enabled']) || empty($provider['app_id'])) {
                continue;
            }

            $providers[$name] = match ($name) {
                UserSocialIdentity::PROVIDER_WECHAT => new WechatProvider(
                    (string) $provider['app_id'],
                    self::requireSecret($provider, $name),
                    $transport,
                ),
                UserSocialIdentity::PROVIDER_QQ => new QqProvider((string) $provider['app_id'], $transport),
                default => throw new RuntimeException("identity.social.providers.$name 不是支持的平台"),
            };
        }

        return new self($providers);
    }

    private static function requireSecret(array $provider, string $name): string
    {
        if (empty($provider['secret'])) {
            throw new RuntimeException("identity.social.providers.$name.secret 未配置");
        }

        return (string) $provider['secret'];
    }

    public function supports(string $provider): bool
    {
        return isset($this->providers[$provider]);
    }

    /** 平台未配置或开关未打开时统一按「不支持」处理，不对外暴露配置状态 */
    public function assertAvailable(string $provider): void
    {
        if (!isset($this->providers[$provider])) {
            throw new BusinessException(ErrorCode::SOCIAL_PROVIDER_UNAVAILABLE, '不支持的登录平台', 404);
        }
    }

    public function verify(string $provider, string $credential): VerifiedIdentity
    {
        $this->assertAvailable($provider);

        return $this->providers[$provider]->verify($credential);
    }
}
