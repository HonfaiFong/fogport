<?php

namespace app\Modules\Identity\Social;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Identity\Model\UserSocialIdentity;
use support\Log;

/**
 * 微信移动应用登录。
 *
 * 客户端把 challenge 作为 OAuth state 传给微信 SDK，回调时核对 state 原样返回后，再提交 challenge + code；
 * 服务端用移动应用的 AppID / AppSecret 调官方接口换取 openid
 * （https://developers.weixin.qq.com/doc/oplatform/Mobile_App/WeChat_Login/Development_Guide.md）。
 * code 由微信保证一次性（已使用返回 40163，无效返回 40029）。
 */
final class WechatProvider implements SocialProvider
{
    public const string TOKEN_URL = 'https://api.weixin.qq.com/sns/oauth2/access_token';

    /** 微信明确表示授权 code 无效 / 已被使用：需要用户重新发起授权，不属于上游故障 */
    private const array REJECTED_CODES = [40029, 40163];

    public function __construct(
        private readonly string $appId,
        private readonly string $secret,
        private readonly SocialHttpTransport $http,
    ) {
    }

    public function provider(): string
    {
        return UserSocialIdentity::PROVIDER_WECHAT;
    }

    public function verify(string $credential): VerifiedIdentity
    {
        $body = $this->http->getJson(self::TOKEN_URL, [
            'appid' => $this->appId,
            'secret' => $this->secret,
            'code' => $credential,
            'grant_type' => 'authorization_code',
        ]);

        if (isset($body['errcode']) && (int) $body['errcode'] !== 0) {
            $errcode = (int) $body['errcode'];
            $rejected = in_array($errcode, self::REJECTED_CODES, true);
            Log::warning('wechat code exchange rejected', ['errcode' => $errcode, 'credential_rejected' => $rejected]);
            throw new BusinessException(
                $rejected ? ErrorCode::SOCIAL_CREDENTIAL_REJECTED : ErrorCode::SOCIAL_UPSTREAM_ERROR,
                '',
                $rejected ? 400 : 502,
            );
        }

        $openid = $body['openid'] ?? null;
        if (!is_string($openid) || $openid === '') {
            Log::warning('wechat code exchange returned no openid');
            throw new BusinessException(ErrorCode::SOCIAL_UPSTREAM_ERROR, '', 502);
        }

        // access_token / refresh_token / unionid 用完即弃：不落库，也不用于拉取昵称头像
        return new VerifiedIdentity($this->provider(), $this->appId, $openid);
    }
}
