<?php

namespace app\Modules\Identity\Controller;

use JsonException;
use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\support\ApiResponse;
use support\Request;
use support\Response;

/**
 * 真身自助：资料查看 / 修改、第三方绑定列表与绑定、注销。全部需要登录态。
 */
final class MeController extends Controller
{
    /**
     * GET /v1/me
     *
     * @throws JsonException
     */
    public function show(Request $request): Response
    {
        return ApiResponse::ok($request, $this->account->profile(self::identity($request)['user_id']));
    }

    /**
     * PATCH /v1/me：只允许 nickname / bio / gender，缺省字段保留原值
     *
     * @throws JsonException
     */
    public function update(Request $request): Response
    {
        $body = self::body($request);
        self::rejectUnknownFields($body, ['nickname', 'bio', 'gender']);

        return ApiResponse::ok($request, $this->account->updateProfile(self::identity($request)['user_id'], self::profilePatch($body)));
    }

    /**
     * DELETE /v1/me：需要与本会话绑定的重新验证票据
     *
     * @throws JsonException
     */
    public function destroy(Request $request): Response
    {
        $body = self::body($request);
        self::rejectUnknownFields($body, ['reauth_ticket']);

        $identity = self::identity($request);
        $this->account->delete($identity['user_id'], $identity['sid'], self::requireString($body, 'reauth_ticket', 64));

        return ApiResponse::noContent($request);
    }

    /**
     * GET /v1/me/identities
     *
     * @throws JsonException
     */
    public function identities(Request $request): Response
    {
        return ApiResponse::ok($request, $this->account->identities(self::identity($request)['user_id']));
    }

    /**
     * POST /v1/me/identities/{provider}
     *
     * @throws JsonException
     */
    public function bind(Request $request, string $provider): Response
    {
        $provider = self::providerName($provider);
        $body = self::body($request);
        self::rejectUnknownFields($body, ['reauth_ticket', 'challenge', self::credentialField($provider)]);
        $identity = self::identity($request);

        return ApiResponse::ok($request, $this->account->bind(
            $identity['user_id'],
            $identity['sid'],
            $provider,
            self::requireString($body, 'reauth_ticket', 64),
            self::requireString($body, 'challenge', 64),
            self::credential($body, $provider),
        ));
    }

    /**
     * PATCH 字段的类型与取值校验，产出只包含提交字段（含显式 null）的补丁。
     *
     * @return array<string, string|int|null>
     */
    private static function profilePatch(array $body): array
    {
        $patch = [];

        if (array_key_exists('nickname', $body)) {
            $nickname = is_string($body['nickname']) ? trim($body['nickname']) : '';
            if ($nickname === '' || mb_strlen($nickname) > 32 || preg_match('/[\x00-\x1F\x7F]/', $nickname)) {
                throw new BusinessException(ErrorCode::INVALID_PARAM, '昵称需为 1-32 个可见字符', 400);
            }
            $patch['nickname'] = $nickname;
        }

        if (array_key_exists('bio', $body)) {
            $bio = $body['bio'] === null ? null : (is_string($body['bio']) ? trim($body['bio']) : false);
            // 允许换行，拒绝其余控制字符
            if ($bio === false || ($bio !== null && (mb_strlen($bio) > 255 || preg_match('/[\x00-\x09\x0B-\x1F\x7F]/', $bio)))) {
                throw new BusinessException(ErrorCode::INVALID_PARAM, '简介需为不超过 255 个字符的文本', 400);
            }
            $patch['bio'] = $bio === '' ? null : $bio;
        }

        if (array_key_exists('gender', $body)) {
            $gender = $body['gender'];
            // 只接受 JSON 整数 0 / 1 / 2 或 null：true、"1"、1.0 都不算
            if ($gender !== null && !in_array($gender, [0, 1, 2], true)) {
                throw new BusinessException(ErrorCode::INVALID_PARAM, '性别取值无效', 400);
            }
            $patch['gender'] = $gender;
        }

        return $patch;
    }
}
