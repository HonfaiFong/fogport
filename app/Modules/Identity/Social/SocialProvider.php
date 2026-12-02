<?php

namespace app\Modules\Identity\Social;

use app\exception\BusinessException;

/**
 * 单个第三方平台的身份校验器。
 *
 * 实现类只信任平台接口的返回值：不读取客户端提交的 openid / AppID，不持久化平台凭据与原始响应。
 */
interface SocialProvider
{
    /** 平台标识，同时是 user_social_identities.provider 的取值 */
    public function provider(): string;

    /**
     * 用平台凭据换取已验证的身份。
     *
     * @param string $credential 微信为 SDK 回传的一次性授权 code；QQ 为 SDK 返回的 access_token
     * @throws BusinessException 凭据被平台拒绝（SOCIAL_CREDENTIAL_REJECTED）或上游不可用（SOCIAL_UPSTREAM_ERROR）
     */
    public function verify(string $credential): VerifiedIdentity;
}
