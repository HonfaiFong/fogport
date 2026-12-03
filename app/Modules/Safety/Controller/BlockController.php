<?php

namespace app\Modules\Safety\Controller;

use app\Modules\Safety\Service\BlockService;
use app\support\ApiResponse;
use JsonException;
use app\support\Http\Validator;
use support\Request;
use support\Response;
use Throwable;

/**
 * 穿透马甲拉黑：全部需要登录态，block 场景按用户限流。
 *
 * 载体白名单 CAN / COMMENT / CONVERSATION 在入口即拒绝 USER——公开主页不存在拉黑入口，
 * 严禁客户端传目标 user_id。列表只输出 BlockPresenter 白名单字段，防反推对方身份。
 */
final class BlockController
{
    /** 载体白名单：绝对禁止 USER */
    private const array TARGET_TYPE = ['required', 'string', 'in:CAN,COMMENT,CONVERSATION'];

    private const array TARGET_ID = ['required', 'string', 'uuid36'];

    public function __construct(private readonly BlockService $blocks)
    {
    }

    /**
     * POST /v1/blocks/by-target
     *
     * @throws JsonException
     */
    public function store(Request $request): Response
    {
        $data = Validator::validateJson($request, [
            'target_type' => self::TARGET_TYPE,
            'target_id' => self::TARGET_ID,
        ]);

        $block = $this->blocks->blockByTarget($request->requireIdentity()['user_id'], $data['target_type'], $data['target_id']);

        return ApiResponse::ok($request, $block, 201);
    }

    /**
     * GET /v1/blocks?limit=&cursor=
     *
     * @throws JsonException
     */
    public function index(Request $request): Response
    {
        $limit = filter_var($request->get('limit', '20'), FILTER_VALIDATE_INT);
        $cursor = $request->get('cursor');
        $cursor = is_string($cursor) && $cursor !== '' ? $cursor : null;

        return ApiResponse::ok($request, $this->blocks->listForUser($request->requireIdentity()['user_id'], $limit === false ? 20 : $limit, $cursor));
    }

    /**
     * DELETE /v1/blocks/{blockId}
     *
     * @throws Throwable
     */
    public function destroy(Request $request, string $blockId): Response
    {
        $this->blocks->unblock($request->requireIdentity()['user_id'], $blockId);

        return ApiResponse::noContent($request);
    }
}
