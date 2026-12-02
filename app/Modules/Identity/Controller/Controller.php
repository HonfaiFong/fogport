<?php

namespace app\Modules\Identity\Controller;

use Throwable;
use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Identity\Model\UserSocialIdentity;
use app\Modules\Identity\Service\AccountService;
use app\Modules\Identity\Service\AuthService;
use app\Modules\Identity\Service\TicketStore;
use app\Modules\Identity\Service\TokenService;
use app\Modules\Identity\Social\SocialVerifier;
use JsonException;
use support\Redis;
use support\Request;
use stdClass;

/**
 * Identity 模块控制器基类。
 *
 * app.controller_reuse = false：控制器按请求实例化，因此依赖在这里按请求装配
 * （Redis 连接来自请求级连接池，请求结束自动归还）。控制器只做入参校验、调用 Service 与组装响应。
 */
abstract class Controller
{
    /** 各平台的凭据字段：微信为 SDK 回传的一次性授权 code，QQ 为 SDK 返回的 access_token */
    private const array CREDENTIAL_FIELDS = [
        UserSocialIdentity::PROVIDER_WECHAT => 'code',
        UserSocialIdentity::PROVIDER_QQ => 'access_token',
    ];

    private const string CONTROL_CHARS = '/[\x00-\x1F\x7F]/';

    protected AuthService $auth;
    protected AccountService $account;
    protected TokenService $tokens;

    /** @throws Throwable */
    public function __construct()
    {
        $config = config('identity');
        $redis = Redis::connection();
        $tickets = new TicketStore($redis, (int) $config['ticket_ttl']);
        $social = SocialVerifier::fromConfig($config['social']);

        $this->tokens = TokenService::fromConfig($config['jwt']);
        $this->auth = new AuthService($config, $this->tokens, $tickets, $social);
        $this->account = new AccountService($this->tokens, $tickets, $social);
    }

    /**
     * 严格解析请求体：必须是 application/json（或 +json）、内容必须是 JSON 对象，空对象 `{}` 合法。
     * 不走 $request->post()：它会把非法 JSON、null、表单编码都吞成空数组，导致非法请求体被当成合法补丁。
     */
    protected static function body(Request $request): array
    {
        $mediaType = trim(strtolower((string) (strtok((string) $request->header('content-type', ''), ';') ?: '')));
        if ($mediaType !== 'application/json' && !preg_match('~^application/[\w.+-]+\+json$~', $mediaType)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '请求体必须使用 application/json', 400);
        }

        try {
            $decoded = json_decode($request->rawBody(), false, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '请求体不是合法的 JSON', 400);
        }
        // 用 stdClass 区分 JSON 对象与列表：`[]` 与 `{}` 转成关联数组后都是 []
        if (!$decoded instanceof stdClass) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '请求体必须是 JSON 对象', 400);
        }

        return (array) $decoded;
    }

    /** 受保护路由上的登录态 [user_id, sid] */
    protected static function identity(Request $request): array
    {
        return $request->requireIdentity();
    }

    /** 只接受白名单字段，status / trust_score / avatar_key 之类的越权字段一律拒绝 */
    protected static function rejectUnknownFields(array $body, array $allowed): void
    {
        if (array_diff(array_keys($body), $allowed) !== []) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '存在不允许提交的字段', 400);
        }
    }

    /** 必填字符串：非空、不超长、不含控制字符 */
    protected static function requireString(array $body, string $field, int $maxLength): string
    {
        $value = $body[$field] ?? null;
        if (!is_string($value) || $value === '' || mb_strlen($value) > $maxLength || preg_match(self::CONTROL_CHARS, $value)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, "参数 $field 缺失或格式错误", 400);
        }

        return $value;
    }

    /** 路由里的平台名只允许小写字母，拼接日志与错误信息前先挡掉任意输入 */
    protected static function providerName(string $provider): string
    {
        if (!preg_match('/^[a-z]{2,16}$/', $provider)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '参数 provider 格式错误', 400);
        }

        return $provider;
    }

    protected static function credentialField(string $provider): string
    {
        return self::CREDENTIAL_FIELDS[$provider]
            ?? throw new BusinessException(ErrorCode::SOCIAL_PROVIDER_UNAVAILABLE, '不支持的登录平台', 404);
    }

    protected static function credential(array $body, string $provider): string
    {
        return self::requireString($body, self::credentialField($provider), 512);
    }
}
