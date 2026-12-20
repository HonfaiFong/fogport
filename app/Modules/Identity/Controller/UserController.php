<?php

namespace app\Modules\Identity\Controller;

use app\Modules\Identity\Service\AccountService;
use app\Modules\Media\Facade\MediaFacade;
use app\support\ApiResponse;
use JsonException;
use support\Request;
use support\Response;

/**
 * 公开真身主页：GET /v1/users/{userId}。需要登录态。
 *
 * 防枚举口径：非法 UUID、双向拉黑、账号不存在或已封禁统一 404，不区分具体原因；
 * 出站经 ProfilePresenter 白名单渲染，trust_score 等内部字段永不输出。
 */
final readonly class UserController
{
    public function __construct(private AccountService $account)
    {
    }

    /** @throws JsonException */
    public function avatar(Request $request, string $userId, string $mediaId): Response
    {
        $user = $this->account->publicProfile($request->requireIdentity()['user_id'], $userId);

        return ApiResponse::ok($request, MediaFacade::access($mediaId, 'AVATAR', $user['id']));
    }

    /**
     * @throws JsonException
     */
    public function show(Request $request, string $userId): Response
    {
        return ApiResponse::ok($request, $this->account->publicProfile($request->requireIdentity()['user_id'], $userId));
    }
}
