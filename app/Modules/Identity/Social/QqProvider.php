<?php

namespace app\Modules\Identity\Social;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Identity\Model\UserSocialIdentity;
use support\Log;

/**
 * QQ 互联移动应用登录。
 *
 * 客户端提交 challenge + SDK 返回的 access_token；服务端调用官方 OpenID 接口验证 token 并取得 openid
 * （https://wiki.connect.qq.com/获取用户openid_oauth2-0/）。接口返回的 client_id 必须等于本服务登记的
 * AppID，否则说明 token 不是签给本应用的，一律拒绝；客户端自报的 openid / AppID 永不采信。
 *
 * 注意：官方 OpenID 接口文档以 PC 网站接入为例，移动应用需真机验收后才能在生产打开该平台开关。
 */
final class QqProvider implements SocialProvider
{
    public const string ME_URL = 'https://graph.qq.com/oauth2.0/me';

    public function __construct(
        private readonly string $appId,
        private readonly SocialHttpTransport $http,
    ) {
    }

    public function provider(): string
    {
        return UserSocialIdentity::PROVIDER_QQ;
    }

    public function verify(string $credential): VerifiedIdentity
    {
        // fmt=json：否则默认返回 JSONP 包装
        $body = $this->http->getJson(self::ME_URL, ['access_token' => $credential, 'fmt' => 'json']);

        if (isset($body['error'])) {
            Log::warning('qq openid lookup rejected', ['error' => (int) $body['error']]);
            throw new BusinessException(ErrorCode::SOCIAL_CREDENTIAL_REJECTED, '', 400);
        }

        // token 不是签给本应用的：按凭据无效处理，并留下安全日志
        if ((string) ($body['client_id'] ?? '') !== $this->appId) {
            Log::error('qq openid client_id does not match configured app id');
            throw new BusinessException(ErrorCode::SOCIAL_CREDENTIAL_REJECTED, '', 400);
        }

        $openid = $body['openid'] ?? null;
        if (!is_string($openid) || $openid === '') {
            Log::warning('qq openid lookup returned no openid');
            throw new BusinessException(ErrorCode::SOCIAL_UPSTREAM_ERROR, '', 502);
        }

        return new VerifiedIdentity($this->provider(), $this->appId, $openid);
    }
}
