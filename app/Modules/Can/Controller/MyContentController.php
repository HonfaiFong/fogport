<?php

declare(strict_types=1);

namespace app\Modules\Can\Controller;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Can\Service\MyContentService;
use app\support\ApiResponse;
use app\support\Http\JsonInput;
use JsonException;
use support\Request;
use support\Response;

/**
 * 个人中心本人内容只读接口（M7）：
 * - GET /v1/me/cans     我发布的罐头
 * - GET /v1/me/comments 我的评论
 * - GET /v1/me/likes    我的共鸣
 *
 * 全部需要登录态且归属始终取自 requireIdentity()；仅允许 limit（1–50）与 cursor 两个查询参数，
 * 拒绝 user_id / author_user_id / persona_id / sea_id 等任意未知参数。
 */
final class MyContentController
{
    private const int MAX_LIMIT = 50;

    public function __construct(private readonly MyContentService $myContent)
    {
    }

    /**
     * GET /v1/me/cans?limit=&cursor=
     *
     * @throws JsonException
     */
    public function cans(Request $request): Response
    {
        ['limit' => $limit, 'cursor' => $cursor] = self::parseListQuery($request);

        return ApiResponse::ok(
            $request,
            $this->myContent->listMyCans($request->requireIdentity()['user_id'], $limit, $cursor),
        );
    }

    /**
     * GET /v1/me/comments?limit=&cursor=
     *
     * @throws JsonException
     */
    public function comments(Request $request): Response
    {
        ['limit' => $limit, 'cursor' => $cursor] = self::parseListQuery($request);

        return ApiResponse::ok(
            $request,
            $this->myContent->listMyComments($request->requireIdentity()['user_id'], $limit, $cursor),
        );
    }

    /**
     * GET /v1/me/likes?limit=&cursor=
     *
     * @throws JsonException
     */
    public function likes(Request $request): Response
    {
        ['limit' => $limit, 'cursor' => $cursor] = self::parseListQuery($request);

        return ApiResponse::ok(
            $request,
            $this->myContent->listMyLikes($request->requireIdentity()['user_id'], $limit, $cursor),
        );
    }

    /**
     * 三条路由共享严格查询入参解析：
     * 1. 白名单仅允许 limit / cursor（复用 JsonInput::rejectUnknownFields）；
     * 2. 复用 ListQuery::limitAndCursor 解析类型，并显式强制 limit ∈ [1, 50]（越界 400）。
     *
     * @return array{limit: int, cursor: ?string}
     *
     * @throws BusinessException
     */
    private static function parseListQuery(Request $request): array
    {
        $query = $request->get();
        if (is_array($query)) {
            JsonInput::rejectUnknownFields($query, ['limit', 'cursor']);
        }

        $parsed = ListQuery::limitAndCursor($request);
        if ($parsed['limit'] < 1 || $parsed['limit'] > self::MAX_LIMIT) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '参数 limit 缺失或格式错误', 400);
        }

        return $parsed;
    }
}
