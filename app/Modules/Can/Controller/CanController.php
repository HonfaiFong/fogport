<?php

namespace app\Modules\Can\Controller;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Can\Service\CanPool;
use app\Modules\Can\Service\CanService;
use app\Modules\Media\Facade\MediaFacade;
use app\support\ApiResponse;
use app\support\Http\Validator;
use JsonException;
use Throwable;
use support\Request;
use support\Response;

/**
 * 罐头：发布 / 海列表 / 详情 / 作者删除。全部需要登录态，发布按用户限流。
 *
 * 身份规则：identity_mode 必填；PERSONA 时本人有效 persona_id 条件必填（显式 null 放行）；
 * show_guardian 仅 REAL 可开启；visibility 只允许 PUBLIC / PRIVATE（默认 PUBLIC）。
 */
final class CanController
{
    private const array CONTENT = ['required', 'string', 'non_empty', 'no_ctrl_except_newline', 'max:2000'];

    private const array IDENTITY_MODE = ['required', 'string', 'in:REAL,PERSONA'];

    private const array VISIBILITY = ['nullable', 'string', 'in:PUBLIC,PRIVATE'];

    public function __construct(
        private readonly CanService $cans,
        private readonly CanPool $pools,
    ) {
    }

    /** sea_id 是 SMALLINT：严格整数且必须在合法范围内，越界在入口 400 而不是让 PG 报溢出 */
    private const array SEA_ID = ['required', 'strict_int', 'integer', 'min:1', 'max:32767'];

    /**
     * POST /v1/cans
     *
     * @throws JsonException
     */
    public function store(Request $request): Response
    {
        $data = Validator::validateJson($request, [
            'sea_id' => self::SEA_ID,
            'content' => self::CONTENT,
            'media_ids' => ['array', 'list', 'max:1'],
            'media_ids.*' => ['required', 'uuid36'],
            'identity_mode' => self::IDENTITY_MODE,
            // PERSONA 时条件必填；显式 null 放行（REAL 分支由服务拒绝非 null）
            'persona_id' => ['required_if:identity_mode,PERSONA', 'nullable', 'uuid36'],
            'visibility' => self::VISIBILITY,
            'allow_comment' => ['nullable', 'strict_bool'],
            'show_guardian' => ['nullable', 'strict_bool'],
        ], [
            'content.max' => '正文需为 1-2000 个可见字符',
        ]);

        $view = $this->cans->createCan(
            $request->requireIdentity()['user_id'],
            $data['sea_id'],
            $data['content'],
            $data['identity_mode'],
            $data['persona_id'] ?? null,
            $data['visibility'] ?? null,
            $data['allow_comment'] ?? null,
            $data['show_guardian'] ?? null,
            $data['media_ids'] ?? [],
        );

        return ApiResponse::ok($request, $view, 201);
    }

    /**
     * GET /v1/cans?sea_id=&limit=&cursor=
     *
     * @throws BusinessException sea_id / limit / cursor 错误输入一律 400（limit 数值范围由服务收敛）
     * @throws JsonException
     */
    public function index(Request $request): Response
    {
        $seaId = filter_var($request->get('sea_id'), FILTER_VALIDATE_INT);
        if ($seaId === false || $seaId < 1 || $seaId > 32767) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '参数 sea_id 缺失或格式错误', 400);
        }
        ['limit' => $limit, 'cursor' => $cursor] = ListQuery::limitAndCursor($request);

        $page = $this->cans->listBySea($request->requireIdentity()['user_id'], $seaId, $limit, $cursor);

        return ApiResponse::ok($request, $page);
    }

    /**
     * POST /v1/cans/pick
     *
     * @throws JsonException
     * @throws Throwable 捞罐池 Redis 故障（全局异常处理器统一信封）
     */
    public function pick(Request $request): Response
    {
        $data = Validator::validateJson($request, ['sea_id' => self::SEA_ID]);

        $item = $this->pools->pick($request->requireIdentity()['user_id'], $data['sea_id']);

        return ApiResponse::ok($request, ['item' => $item]);
    }

    /** @throws JsonException */
    public function media(Request $request, string $canId, string $mediaId): Response
    {
        $can = $this->cans->showCan($request->requireIdentity()['user_id'], $canId);

        return ApiResponse::ok($request, MediaFacade::access($mediaId, 'CAN_IMAGE', $can['id']));
    }

    /**
     * GET /v1/cans/{canId}
     *
     * @throws JsonException
     */
    public function show(Request $request, string $canId): Response
    {
        return ApiResponse::ok($request, $this->cans->showCan($request->requireIdentity()['user_id'], $canId));
    }

    /**
     * DELETE /v1/cans/{canId}
     *
     * @throws JsonException
     */
    public function destroy(Request $request, string $canId): Response
    {
        $this->cans->deleteCan($request->requireIdentity()['user_id'], $canId);

        return ApiResponse::noContent($request);
    }
}
