<?php

declare(strict_types=1);

namespace app\Modules\Identity\Controller;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Identity\Model\UserSocialIdentity;

/**
 * 第三方平台路由入参的极薄静态 helper。
 *
 * 只做两件事：路由平台名的格式防线、平台 → 凭据字段名的映射。
 * 凭据值本身的校验由 Validator 声明式规则完成，业务语义在 SocialVerifier / AuthService。
 */
final class ProviderInput
{
    /** 各平台的凭据字段：微信为 SDK 回传的一次性授权 code，QQ 为 SDK 返回的 access_token */
    private const array CREDENTIAL_FIELDS = [
        UserSocialIdentity::PROVIDER_WECHAT => 'code',
        UserSocialIdentity::PROVIDER_QQ => 'access_token',
    ];

    /** 路由里的平台名只允许小写字母，拼接日志与错误信息前先挡掉任意输入 */
    public static function name(string $provider): string
    {
        if (!preg_match('/^[a-z]{2,16}$/', $provider)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '参数 provider 格式错误', 400);
        }

        return $provider;
    }

    /** 平台对应的请求体凭据字段名；未支持的平台在装配规则前即拒绝 */
    public static function credentialField(string $provider): string
    {
        return self::CREDENTIAL_FIELDS[$provider]
            ?? throw new BusinessException(ErrorCode::SOCIAL_PROVIDER_UNAVAILABLE, '不支持的登录平台', 404);
    }
}
