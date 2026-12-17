<?php

namespace app\Modules\Can\Controller;

use app\Modules\Can\Enum\CommentDirection;
use app\Modules\Can\Service\CommentService;
use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\support\ApiResponse;
use app\support\Http\JsonInput;
use app\support\Http\Validator;
use JsonException;
use support\Request;
use support\Response;

/**
 * 评论：需要登录态，comment 场景按用户限流。
 *
 * 身份规则与罐头一致：identity_mode 必填；PERSONA 时本人有效 persona_id 条件必填；
 * 首条评论锁定全帖身份，之后模式 / 分身不一致 409 CAN_IDENTITY_LOCKED。
 * 读接口复用通用读路径不限流；M8 新增的两个上下文接口（锚点定位 / 上下文翻页）
 * 严格校验查询参数白名单，既有列表接口 index() 维持原行为。
 */
final class CommentController
{
    /** 评论正文契约：1~500 可见字符，保留换行，拒绝控制字符 */
    private const array CONTENT = ['required', 'string', 'non_empty', 'no_ctrl_except_newline', 'max:500'];

    private const array IDENTITY_MODE = ['required', 'string', 'in:REAL,PERSONA'];

    private const int MAX_LIMIT = 50;

    private const int DEFAULT_LIMIT = 20;

    private const int DEFAULT_RADIUS = 10;

    private const int MAX_RADIUS = 20;

    public function __construct(private readonly CommentService $comments)
    {
    }

    /**
     * POST /v1/cans/{canId}/comments
     *
     * @throws JsonException
     */
    public function store(Request $request, string $canId): Response
    {
        $data = Validator::validateJson($request, [
            'content' => self::CONTENT,
            'identity_mode' => self::IDENTITY_MODE,
            // PERSONA 时条件必填；显式 null 放行（REAL 分支由服务拒绝非 null）
            'persona_id' => ['required_if:identity_mode,PERSONA', 'nullable', 'uuid36'],
            'reply_to_id' => ['nullable', 'uuid36'],
        ], [
            'content.max' => '正文需为 1-500 个可见字符',
        ]);

        $view = $this->comments->postComment(
            $request->requireIdentity()['user_id'],
            $canId,
            $data['content'],
            $data['identity_mode'],
            $data['persona_id'] ?? null,
            $data['reply_to_id'] ?? null,
        );

        return ApiResponse::ok($request, $view, 201);
    }

    /**
     * GET /v1/cans/{canId}/comments?limit=&cursor=（旧→新）
     *
     * @throws JsonException
     */
    public function index(Request $request, string $canId): Response
    {
        ['limit' => $limit, 'cursor' => $cursor] = ListQuery::limitAndCursor($request);

        $page = $this->comments->listComments($request->requireIdentity()['user_id'], $canId, $limit, $cursor);

        return ApiResponse::ok($request, $page);
    }

    /**
     * GET /v1/cans/{canId}/comments/{commentId}/context?radius=
     * 锚点定位：radius 默认 10，范围 1–20；严格查询参数白名单（仅 radius）。
     *
     * @throws JsonException
     */
    public function context(Request $request, string $canId, string $commentId): Response
    {
        $query = $request->get();
        if (is_array($query)) {
            JsonInput::rejectUnknownFields($query, ['radius']);
        }
        $radius = ListQuery::positiveInt($request, 'radius', self::DEFAULT_RADIUS, self::MAX_RADIUS);

        return ApiResponse::ok(
            $request,
            $this->comments->commentContext($request->requireIdentity()['user_id'], $canId, $commentId, $radius),
        );
    }

    /**
     * GET /v1/cans/{canId}/comments/context-page?direction=&cursor=&limit=
     * 上下文单侧翻页：direction 必填 older|newer，cursor 必填，limit 默认 20 范围 1–50；
     * 严格查询参数白名单（仅 direction / cursor / limit）。
     *
     * @throws BusinessException direction / limit / cursor 错误输入一律 400
     * @throws JsonException
     */
    public function contextPage(Request $request, string $canId): Response
    {
        $query = $request->get();
        if (is_array($query)) {
            JsonInput::rejectUnknownFields($query, ['direction', 'cursor', 'limit']);
        }

        $directionParam = $request->get('direction');
        $direction = is_string($directionParam) ? CommentDirection::tryFrom($directionParam) : null;
        if ($direction === null) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '参数 direction 缺失或格式错误', 400);
        }
        $cursor = $request->get('cursor');
        if (!is_string($cursor) || $cursor === '') {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '参数 cursor 缺失或格式错误', 400);
        }
        $limit = ListQuery::positiveInt($request, 'limit', self::DEFAULT_LIMIT, self::MAX_LIMIT);

        return ApiResponse::ok(
            $request,
            $this->comments->commentContextPage($request->requireIdentity()['user_id'], $canId, $direction, $cursor, $limit),
        );
    }
}
