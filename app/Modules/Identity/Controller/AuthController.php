<?php

namespace app\Modules\Identity\Controller;

use app\support\ApiResponse;
use support\Request;
use support\Response;

/**
 * 第三方登录与会话：挑战 / 登录 / 注册 / 刷新 / 退出 / 重新验证，以及被封禁账号的注销申请。
 */
final class AuthController extends Controller
{
    /** POST /v1/auth/social/challenges（匿名；绑定 / 重新验证用途需登录态） */
    public function challenge(Request $request): Response
    {
        $body = self::body($request);
        self::rejectUnknownFields($body, ['provider', 'purpose']);

        $identity = $request->identity();

        return ApiResponse::ok($request, $this->auth->createChallenge(
            self::providerName(self::requireString($body, 'provider', 16)),
            self::requireString($body, 'purpose', 16),
            $identity['user_id'] ?? null,
            $identity['sid'] ?? null,
        ));
    }

    /** POST /v1/auth/social/{provider}/login（匿名） */
    public function socialLogin(Request $request, string $provider): Response
    {
        $provider = self::providerName($provider);
        $body = self::body($request);
        self::rejectUnknownFields($body, ['challenge', self::credentialField($provider)]);

        return ApiResponse::ok($request, $this->auth->socialLogin(
            $provider,
            self::requireString($body, 'challenge', 64),
            self::credential($body, $provider),
        ));
    }

    /** POST /v1/auth/register（匿名）：新建账号 201，复用并发注册已建立的账号 200 */
    public function register(Request $request): Response
    {
        $body = self::body($request);
        self::rejectUnknownFields($body, ['registration_ticket', 'terms_version', 'privacy_version']);

        $registration = $this->auth->register(
            self::requireString($body, 'registration_ticket', 64),
            self::requireString($body, 'terms_version', 32),
            self::requireString($body, 'privacy_version', 32),
        );

        return ApiResponse::ok($request, $registration['data'], $registration['created'] ? 201 : 200);
    }

    /** POST /v1/auth/refresh（匿名） */
    public function refresh(Request $request): Response
    {
        $body = self::body($request);
        self::rejectUnknownFields($body, ['refresh_token']);

        return ApiResponse::ok($request, $this->tokens->refresh(self::requireString($body, 'refresh_token', 128))->toArray());
    }

    /** POST /v1/auth/logout */
    public function logout(Request $request): Response
    {
        $identity = self::identity($request);
        $this->tokens->revoke($identity['user_id'], $identity['sid']);

        return ApiResponse::ok($request);
    }

    /** POST /v1/auth/logout-all */
    public function logoutAll(Request $request): Response
    {
        $this->tokens->revokeAll(self::identity($request)['user_id']);

        return ApiResponse::ok($request);
    }

    /** POST /v1/auth/reauth/{provider}：action 声明票据只能用于 bind 还是 delete */
    public function reauth(Request $request, string $provider): Response
    {
        $provider = self::providerName($provider);
        $body = self::body($request);
        self::rejectUnknownFields($body, ['challenge', 'action', self::credentialField($provider)]);

        $identity = self::identity($request);

        return ApiResponse::ok($request, $this->auth->reauth(
            $provider,
            self::requireString($body, 'challenge', 64),
            self::credential($body, $provider),
            $identity['user_id'],
            $identity['sid'],
            self::requireString($body, 'action', 16),
        ));
    }

    /** POST /v1/auth/deletion/requests（匿名，仅被封禁账号） */
    public function requestDeletion(Request $request): Response
    {
        $body = self::body($request);
        $provider = self::providerName(self::requireString($body, 'provider', 16));
        self::rejectUnknownFields($body, ['provider', 'challenge', self::credentialField($provider)]);

        return ApiResponse::ok($request, $this->auth->requestDeletion(
            $provider,
            self::requireString($body, 'challenge', 64),
            self::credential($body, $provider),
        ));
    }

    /** POST /v1/auth/deletion/confirm（匿名） */
    public function confirmDeletion(Request $request): Response
    {
        $body = self::body($request);
        self::rejectUnknownFields($body, ['deletion_ticket']);

        $this->account->confirmDeletion(self::requireString($body, 'deletion_ticket', 64));

        return ApiResponse::noContent($request);
    }
}
