<?php

namespace app\Modules\Identity\Controller;

use app\Modules\Identity\Service\AccountService;
use app\Modules\Identity\Service\AuthService;
use app\Modules\Identity\Service\TokenService;
use app\support\ApiResponse;
use app\support\Http\JsonInput;
use app\support\Http\Validator;
use JsonException;
use support\Request;
use support\Response;

/**
 * 第三方登录与会话：挑战 / 登录 / 注册 / 刷新 / 退出 / 重新验证，以及被封禁账号的注销申请。
 *
 * 依赖由容器经构造函数注入：AuthService / AccountService 为请求级绑定（内含按请求取用的 Redis 票据存储），
 * TokenService 为无状态单例。控制器每请求由容器 make() 重建，不持有任何跨请求状态。
 */
final class AuthController
{
    /** 第三方登录挑战与重新验证票据 */
    private const array CHALLENGE = ['required', 'string', 'no_ctrl', 'max:64'];

    /** 注册 / 重新验证 / 注销等一次性票据 */
    private const array ONE_TIME_TICKET = ['required', 'string', 'no_ctrl', 'max:64'];

    /** 协议与隐私政策版本号 */
    private const array VERSION = ['required', 'string', 'no_ctrl', 'max:32'];

    private const array REFRESH_TOKEN = ['required', 'string', 'no_ctrl', 'max:128'];

    /** 第三方平台凭据（授权 code / access_token） */
    private const array CREDENTIAL = ['required', 'string', 'no_ctrl', 'max:512'];

    private const array PROVIDER = ['required', 'string', 'no_ctrl', 'max:16', 'regex:/^[a-z]{2,16}$/'];

    private const array PURPOSE = ['required', 'string', 'no_ctrl', 'max:16'];

    private const array ACTION = ['required', 'string', 'no_ctrl', 'max:16'];

    public function __construct(
        private readonly AuthService $auth,
        private readonly AccountService $account,
        private readonly TokenService $tokens,
    ) {
    }

    /**
     * POST /v1/auth/social/challenges（匿名；绑定 / 重新验证用途需登录态）
     *
     * @throws JsonException
     */
    public function challenge(Request $request): Response
    {
        $data = Validator::validateJson($request, [
            'provider' => self::PROVIDER,
            'purpose' => self::PURPOSE,
        ]);

        $identity = $request->identity();

        return ApiResponse::ok($request, $this->auth->createChallenge(
            $data['provider'],
            $data['purpose'],
            $identity['user_id'] ?? null,
            $identity['sid'] ?? null,
        ));
    }

    /**
     * POST /v1/auth/social/{provider}/login（匿名）
     *
     * @throws JsonException
     */
    public function socialLogin(Request $request, string $provider): Response
    {
        $provider = ProviderInput::name($provider);
        $data = Validator::validateJson($request, self::exchangeRules($provider));

        return ApiResponse::ok($request, $this->auth->socialLogin(
            $provider,
            $data['challenge'],
            $data[ProviderInput::credentialField($provider)],
        ));
    }

    /**
     * POST /v1/auth/register（匿名）：新建账号 201，复用并发注册已建立的账号 200
     *
     * @throws JsonException
     */
    public function register(Request $request): Response
    {
        $data = Validator::validateJson($request, [
            'registration_ticket' => self::ONE_TIME_TICKET,
            'terms_version' => self::VERSION,
            'privacy_version' => self::VERSION,
        ]);

        $registration = $this->auth->register(
            $data['registration_ticket'],
            $data['terms_version'],
            $data['privacy_version'],
        );

        return ApiResponse::ok($request, $registration['data'], $registration['created'] ? 201 : 200);
    }

    /**
     * POST /v1/auth/refresh（匿名）
     *
     * @throws JsonException
     */
    public function refresh(Request $request): Response
    {
        $data = Validator::validateJson($request, ['refresh_token' => self::REFRESH_TOKEN]);

        return ApiResponse::ok($request, $this->tokens->refresh($data['refresh_token'])->toArray());
    }

    /**
     * POST /v1/auth/logout
     *
     * @throws JsonException
     */
    public function logout(Request $request): Response
    {
        $identity = $request->requireIdentity();
        $this->tokens->revoke($identity['user_id'], $identity['sid']);

        return ApiResponse::ok($request);
    }

    /**
     * POST /v1/auth/logout-all
     *
     * @throws JsonException
     */
    public function logoutAll(Request $request): Response
    {
        $this->tokens->revokeAll($request->requireIdentity()['user_id']);

        return ApiResponse::ok($request);
    }

    /**
     * POST /v1/auth/reauth/{provider}：action 声明票据只能用于 bind 还是 delete
     *
     * @throws JsonException
     */
    public function reauth(Request $request, string $provider): Response
    {
        $provider = ProviderInput::name($provider);
        $data = Validator::validateJson($request, self::exchangeRules($provider) + ['action' => self::ACTION]);

        $identity = $request->requireIdentity();

        return ApiResponse::ok($request, $this->auth->reauth(
            $provider,
            $data['challenge'],
            $data[ProviderInput::credentialField($provider)],
            $identity['user_id'],
            $identity['sid'],
            $data['action'],
        ));
    }

    /**
     * POST /v1/auth/deletion/requests（匿名，仅被封禁账号）
     *
     * @throws JsonException
     */
    public function requestDeletion(Request $request): Response
    {
        $body = JsonInput::body($request);
        // 凭据字段名取决于 provider 的取值，先过 provider 的格式与映射，再装配完整规则；
        // provider 也必须进入白名单，否则会被 rejectUnknownFields 当越权字段拒绝
        $provider = ProviderInput::name(JsonInput::requireString($body, 'provider', 16));
        $data = Validator::validate($body, ['provider' => self::PROVIDER] + self::exchangeRules($provider));

        return ApiResponse::ok($request, $this->auth->requestDeletion(
            $provider,
            $data['challenge'],
            $data[ProviderInput::credentialField($provider)],
        ));
    }

    /**
     * POST /v1/auth/deletion/confirm（匿名）
     *
     * @throws JsonException
     */
    public function confirmDeletion(Request $request): Response
    {
        $data = Validator::validateJson($request, ['deletion_ticket' => self::ONE_TIME_TICKET]);

        $this->account->confirmDeletion($data['deletion_ticket']);

        return ApiResponse::noContent($request);
    }

    /** 凭据交换类请求（登录 / 重新验证 / 注销申请）的共同字段，凭据字段名随平台变化 */
    private static function exchangeRules(string $provider): array
    {
        return [
            'challenge' => self::CHALLENGE,
            ProviderInput::credentialField($provider) => self::CREDENTIAL,
        ];
    }
}
