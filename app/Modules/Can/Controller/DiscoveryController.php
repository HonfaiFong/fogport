<?php

declare(strict_types=1);

namespace app\Modules\Can\Controller;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Can\Enum\DiscoveryMode;
use app\Modules\Can\Service\DiscoveryService;
use app\support\ApiResponse;
use app\support\Http\JsonInput;
use JsonException;
use support\Request;
use support\Response;

/**
 * 跨海发现流（M8）：GET /v1/discovery/cans。全部需要登录态，纯只读
 * （不消耗捞罐名额，不改 seen、池分值、评论计数或通知已读状态）。
 *
 * 严格查询参数白名单：mode（必填 latest|unanswered）、sea_id（可选 SMALLINT 正整数，
 * 未知 / 未开放统一 404）、limit（默认 20，1–50）、cursor（可选）；未知参数一律 400。
 */
final class DiscoveryController
{
    private const int DEFAULT_LIMIT = 20;

    private const int MAX_LIMIT = 50;

    /** sea_id 是 SMALLINT：严格整数且必须在合法范围内，越界在入口 400 而不是让 PG 报溢出 */
    private const int MAX_SEA_ID = 32767;

    public function __construct(private readonly DiscoveryService $discovery)
    {
    }

    /**
     * GET /v1/discovery/cans?mode=&sea_id=&limit=&cursor=
     *
     * @throws BusinessException mode / sea_id / limit / cursor 错误输入一律 400
     * @throws JsonException
     */
    public function cans(Request $request): Response
    {
        $query = $request->get();
        if (is_array($query)) {
            JsonInput::rejectUnknownFields($query, ['mode', 'sea_id', 'limit', 'cursor']);
        }

        $modeParam = $request->get('mode');
        $mode = is_string($modeParam) ? DiscoveryMode::tryFrom($modeParam) : null;
        if ($mode === null) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '参数 mode 缺失或格式错误', 400);
        }

        $seaId = ListQuery::optionalPositiveInt($request, 'sea_id', self::MAX_SEA_ID);
        $limit = ListQuery::positiveInt($request, 'limit', self::DEFAULT_LIMIT, self::MAX_LIMIT);
        $cursor = ListQuery::optionalCursor($request);

        return ApiResponse::ok(
            $request,
            $this->discovery->listCans($request->requireIdentity()['user_id'], $mode, $seaId, $limit, $cursor),
        );
    }
}
