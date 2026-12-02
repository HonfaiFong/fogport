<?php

namespace tests\Support;

use app\Modules\Identity\Social\SocialProvider;
use app\Modules\Identity\Social\VerifiedIdentity;
use app\exception\BusinessException;
use app\exception\ErrorCode;
use Closure;

/**
 * 上游平台桩：不联网，凭据直接映射为身份。
 *
 * 约定：以 reject: 开头的凭据模拟平台拒绝（SOCIAL_CREDENTIAL_REJECTED）；其余凭据视为有效，
 * openid 为 o-{credential}，同一凭据在同一平台下恒等于同一个第三方身份。
 */
final class StubSocialProvider implements SocialProvider
{
    public array $verified = [];

    /** 在"上游往返"期间执行的回调，用来模拟等待上游时会话被退出、账号被封禁等并发变化 */
    public ?Closure $onVerify = null;

    public function __construct(private readonly string $provider)
    {
    }

    public function provider(): string
    {
        return $this->provider;
    }

    public function verify(string $credential): VerifiedIdentity
    {
        $this->verified[] = $credential;
        if ($this->onVerify !== null) {
            ($this->onVerify)();
        }
        if (str_starts_with($credential, 'reject:')) {
            throw new BusinessException(ErrorCode::SOCIAL_CREDENTIAL_REJECTED, '', 400);
        }

        return new VerifiedIdentity($this->provider, "stub-app-$this->provider", "o-$credential");
    }
}
