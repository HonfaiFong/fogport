<?php

namespace app\Modules\Chat\Controller;

use app\Modules\Can\Controller\ListQuery;
use app\Modules\Chat\Service\ConversationService;
use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\support\ApiResponse;
use app\support\Http\Validator;
use JsonException;
use support\Request;
use support\Response;

/**
 * 会话：需要登录态；建聊走 create 场景按用户限流，列表复用通用读路径。
 *
 * 发起私聊绝不传对方 user_id：只传内容来源（罐头 / 评论）与自己的身份选择，
 * 目标由 CanChatFacade 反查；重复建聊同身份复用（200），换初始身份 409。
 */
final class ConversationController
{
    private const array SOURCE_TYPE = ['required', 'string', 'in:CAN,COMMENT'];

    private const array SOURCE_ID = ['required', 'string', 'uuid36'];

    private const array IDENTITY_MODE = ['required', 'string', 'in:REAL,PERSONA'];

    public function __construct(private readonly ConversationService $conversations)
    {
    }

    /**
     * POST /v1/conversations/from-content：新建 201，同来源同身份复用 200。
     *
     * @throws JsonException
     */
    public function store(Request $request): Response
    {
        $data = Validator::validateJson($request, [
            'source_type' => self::SOURCE_TYPE,
            'source_id' => self::SOURCE_ID,
            'my_identity_mode' => self::IDENTITY_MODE,
            // PERSONA 时条件必填；显式 null 放行
            'my_persona_id' => ['required_if:my_identity_mode,PERSONA', 'nullable', 'uuid36'],
        ]);

        // REAL 与分身互斥（与发罐 / 评论同口径的组合校验）：REAL 携带非空 persona_id 一律 400，
        // 缺省或显式 null 有效；PERSONA 的必填 UUID 与归属契约照常
        if ($data['my_identity_mode'] === 'REAL' && ($data['my_persona_id'] ?? null) !== null) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '真身发起不能携带分身', 400);
        }

        ['view' => $view, 'created' => $created] = $this->conversations->fromContent(
            $request->requireIdentity()['user_id'],
            $data['source_type'],
            $data['source_id'],
            $data['my_identity_mode'],
            $data['my_persona_id'] ?? null,
        );

        return ApiResponse::ok($request, $view, $created ? 201 : 200);
    }

    /**
     * GET /v1/conversations?limit=&cursor=（按最近活动时间 keyset，新→旧）
     *
     * @throws JsonException
     */
    public function index(Request $request): Response
    {
        ['limit' => $limit, 'cursor' => $cursor] = ListQuery::limitAndCursor($request);

        return ApiResponse::ok($request, $this->conversations->listForUser($request->requireIdentity()['user_id'], $limit, $cursor));
    }
}
