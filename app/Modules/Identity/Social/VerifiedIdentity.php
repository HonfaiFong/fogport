<?php

namespace app\Modules\Identity\Social;

/**
 * 上游平台返回、服务端已验证的第三方身份。
 *
 * appId 是服务端配置里登记的平台应用（不来自客户端）；openid 由平台接口返回。
 */
final readonly class VerifiedIdentity
{
    public function __construct(
        public string $provider,
        public string $appId,
        public string $openid,
    ) {
    }
}
