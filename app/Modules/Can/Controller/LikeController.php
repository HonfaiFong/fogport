<?php

namespace app\Modules\Can\Controller;

use app\Modules\Can\Service\LikeService;
use app\support\ApiResponse;
use Throwable;
use support\Request;
use support\Response;

/**
 * 共鸣（点赞 / 取消）：需要登录态，like 场景按用户限流；双向幂等，一律 204。
 */
final readonly class LikeController
{
    public function __construct(private LikeService $likes)
    {
    }

    /**
     * POST /v1/cans/{canId}/like
     *
     * @throws Throwable 共鸣事务底层异常（经全局异常处理器传播）
     */
    public function store(Request $request, string $canId): Response
    {
        $this->likes->like($request->requireIdentity()['user_id'], $canId);

        return ApiResponse::noContent($request);
    }

    /**
     * DELETE /v1/cans/{canId}/like
     *
     * @throws Throwable 共鸣事务底层异常（经全局异常处理器传播）
     */
    public function destroy(Request $request, string $canId): Response
    {
        $this->likes->unlike($request->requireIdentity()['user_id'], $canId);

        return ApiResponse::noContent($request);
    }
}
