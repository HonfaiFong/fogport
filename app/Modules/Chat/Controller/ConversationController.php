<?php

namespace app\Modules\Chat\Controller;

use app\Modules\Can\Controller\ListQuery;
use app\Modules\Chat\Enum\ConversationFolder;
use app\Modules\Chat\Enum\ConversationPreferenceField;
use app\Modules\Chat\Service\ConversationService;
use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\support\ApiResponse;
use app\support\Http\JsonInput;
use app\support\Http\Validator;
use JsonException;
use support\Request;
use support\Response;

/**
 * 会话：需要登录态；建聊走 create 场景按用户限流，列表复用通用读路径。
 *
 * 发起私聊绝不传对方 user_id：只传内容来源（罐头 / 评论）与自己的身份选择，
 * 目标由 CanChatFacade 反查；重复建聊同身份复用（200），换初始身份 409。
 * 未读汇总 / 置顶列表为静态路径（先于 {conversationId} 动态组注册），查询参数
 * 严格白名单；偏好设置每次仅允许 pinned 或 archived 之一（严格布尔）。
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
     * 可选 ?folder=inbox|archive 分区：inbox 只返回非归档且非置顶项，archive 只返回本人归档项，
     * 游标域绑定分区；不带 folder 完全保持旧客户端既有契约。
     *
     * @throws JsonException
     */
    public function index(Request $request): Response
    {
        $folder = self::optionalFolder($request);
        if ($folder === null) {
            // 旧契约：limit 缺省 20、非整数 400，范围由服务收敛（老客户端兼容不动）
            ['limit' => $limit, 'cursor' => $cursor] = ListQuery::limitAndCursor($request);
        } else {
            // 分区模式：严格 1..50，越界 / 非整数一律 400（服务不做静默夹紧）
            $limit = ListQuery::positiveInt($request, 'limit', 20, 50);
            $cursor = ListQuery::optionalCursor($request);
        }

        return ApiResponse::ok(
            $request,
            $this->conversations->listForUser($request->requireIdentity()['user_id'], $limit, $cursor, $folder),
        );
    }

    /**
     * GET /v1/conversations/unread-count：三类未读汇总（archived_unread 是 total 子集），
     * 查询参数白名单为空，任何未知参数 400。
     *
     * @throws JsonException
     */
    public function unreadCount(Request $request): Response
    {
        JsonInput::rejectUnknownFields($request->get(), []);

        return ApiResponse::ok($request, $this->conversations->unreadSummary($request->requireIdentity()['user_id']));
    }

    /**
     * GET /v1/conversations/pinned：本人置顶会话独立分页列表（limit 默认 20，严格 1–50）。
     *
     * @throws JsonException
     */
    public function pinned(Request $request): Response
    {
        JsonInput::rejectUnknownFields($request->get(), ['limit', 'cursor']);
        $limit = ListQuery::positiveInt($request, 'limit', 20, 50);

        return ApiResponse::ok(
            $request,
            $this->conversations->listPinned($request->requireIdentity()['user_id'], $limit, ListQuery::optionalCursor($request)),
        );
    }

    /**
     * PATCH /v1/conversations/{conversationId}/preferences：非空 JSON 对象，仅允许
     * pinned 或 archived 之一（严格布尔），返回本人最终偏好状态。
     *
     * @throws JsonException
     */
    public function preferences(Request $request, string $conversationId): Response
    {
        $data = Validator::validateJson($request, [
            'pinned' => ['strict_bool'],
            'archived' => ['strict_bool'],
        ]);
        // validated() 只含出现过的字段：恰好一个字段且必须为布尔（显式 null 400）
        $field = match (true) {
            array_key_exists('pinned', $data) && !array_key_exists('archived', $data) => ConversationPreferenceField::Pinned,
            array_key_exists('archived', $data) && !array_key_exists('pinned', $data) => ConversationPreferenceField::Archived,
            default => throw new BusinessException(ErrorCode::INVALID_PARAM, '每次仅允许设置 pinned 或 archived 之一', 400),
        };
        if (!is_bool($data[$field->value])) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '参数 ' . $field->value . ' 必须为布尔值', 400);
        }

        $state = $this->conversations->updatePreference(
            $request->requireIdentity()['user_id'],
            $conversationId,
            $field,
            $data[$field->value],
        );

        return ApiResponse::ok($request, $state);
    }

    /** @throws JsonException */
    public function closure(Request $request, string $conversationId, string $action): Response
    {
        $data = Validator::validateJson($request, ['close_version' => ['required', 'strict_int', 'integer', 'min:0']]);

        return ApiResponse::ok($request, $this->conversations->changeClosure(
            $request->requireIdentity()['user_id'], $conversationId, $data['close_version'], $action,
        ));
    }

    /** folder 查询参数：缺省 null（旧契约）；出现则必须合法枚举，且分区模式下查询参数白名单 folder / limit / cursor */
    private static function optionalFolder(Request $request): ?ConversationFolder
    {
        $raw = $request->get('folder');
        if ($raw === null) {
            return null;
        }
        $folder = is_string($raw) ? ConversationFolder::tryFrom($raw) : null;
        if ($folder === null) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '参数 folder 取值无效', 400);
        }
        JsonInput::rejectUnknownFields($request->get(), ['folder', 'limit', 'cursor']);

        return $folder;
    }
}
