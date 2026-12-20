<?php

namespace app\Modules\Chat\Controller;

use app\Modules\Chat\Service\MessageService;
use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\support\ApiResponse;
use app\support\Http\JsonInput;
use app\support\Http\Validator;
use JsonException;
use stdClass;
use support\Request;
use support\Response;
use Throwable;

/**
 * 消息：仅会话成员可用；发送走 send 场景按用户限流。
 *
 * seq / 已读水位线上用合法十进制字符串（PG BIGINT 范围）；消息正文契约与罐头一致
 * （1~2000 可见字符，保留换行，拒绝控制字符，敏感词初筛）。body 是一层嵌套对象，
 * 在控制器边界单次读取并做嵌套字段白名单（多余字段拒绝）。
 */
final class MessageController
{
    private const array CLIENT_MSG_ID = ['required', 'string', 'non_empty', 'no_ctrl', 'max:64'];

    private const array MSG_TYPE = ['required', 'string', 'in:TEXT,IMAGE,VOICE'];

    private const array TEXT = ['required', 'string', 'non_empty', 'no_ctrl_except_newline', 'max:2000'];

    private const array MESSAGE_RULES = [
        'client_msg_id' => self::CLIENT_MSG_ID,
        'msg_type' => self::MSG_TYPE,
        'body' => ['required', 'array'],
        'body.text' => self::TEXT,
    ];

    private const array MESSAGE_MESSAGES = [
        'body.text.max' => '正文需为 1-2000 个可见字符',
    ];

    public function __construct(private readonly MessageService $messages)
    {
    }

    /**
     * GET /v1/conversations/{conversationId}/messages?limit=&after_seq=&before_seq=
     * 默认最近一页升序；after_seq（增量）/ before_seq（向前翻页）互斥。
     *
     * @throws JsonException
     */
    public function index(Request $request, string $conversationId): Response
    {
        $limitParam = $request->get('limit');
        $limit = 20;
        if ($limitParam !== null) {
            $limit = filter_var($limitParam, FILTER_VALIDATE_INT);
            if ($limit === false) {
                throw new BusinessException(ErrorCode::INVALID_PARAM, '参数 limit 缺失或格式错误', 400);
            }
        }
        $afterRaw = $request->get('after_seq');
        $beforeRaw = $request->get('before_seq');
        // 增量与向前翻页互斥；seq / 水位一律十进制字符串（数组等非法类型 400）
        if ($afterRaw !== null && $beforeRaw !== null) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, 'after_seq 与 before_seq 不能同时出现', 400);
        }

        $page = $this->messages->listMessages(
            $request->requireIdentity()['user_id'],
            $conversationId,
            $limit,
            self::seqParam($afterRaw, 'after_seq'),
            self::seqParam($beforeRaw, 'before_seq'),
        );

        return ApiResponse::ok($request, $page);
    }

    /**
     * POST /v1/conversations/{conversationId}/messages：首发 201，同 id 同正文幂等重放 200 原序号。
     * 响应含消息视图、当前对端视图、本人水位与补拉位置（last_seq）。
     *
     * @throws JsonException
     */
    public function store(Request $request, string $conversationId): Response
    {
        // JsonInput 保留嵌套对象的 stdClass 形态（区分空对象与空列表）：嵌套 body 归一化后校验
        $data = JsonInput::body($request);
        if (isset($data['body']) && $data['body'] instanceof stdClass) {
            $data['body'] = (array) $data['body'];
        }
        $rules = self::MESSAGE_RULES;
        $media = in_array($data['msg_type'] ?? null, ['IMAGE', 'VOICE'], true);
        if ($media) {
            unset($rules['body.text']);
            $rules['body.media_id'] = ['required', 'uuid36'];
        }
        if (isset($data['body']) && is_array($data['body'])) {
            JsonInput::rejectUnknownFields($data['body'], [$media ? 'media_id' : 'text']);
        }
        $data = Validator::validate($data, $rules, self::MESSAGE_MESSAGES);

        ['view' => $view, 'created' => $created] = $this->messages->send(
            $request->requireIdentity()['user_id'],
            $conversationId,
            $data['client_msg_id'],
            $data['msg_type'],
            $media ? strtolower($data['body']['media_id']) : $data['body']['text'],
        );

        return ApiResponse::ok($request, $view, $created ? 201 : 200);
    }

    /**
     * POST /v1/conversations/{conversationId}/read：上报已读水位 last_read_seq（单调更新），
     * 返回实际生效的本人水位。
     *
     * @throws JsonException
     */
    public function read(Request $request, string $conversationId): Response
    {
        $data = Validator::validateJson($request, [
            'last_read_seq' => ['required', 'string'],
        ]);

        $state = $this->messages->markRead(
            $request->requireIdentity()['user_id'],
            $conversationId,
            self::seqParam($data['last_read_seq'], 'last_read_seq'),
        );

        return ApiResponse::ok($request, $state);
    }

    /**
     * POST /v1/conversations/{conversationId}/reveal：本人单向亮相（重复调用 200 不再写），
     * 返回实际亮相状态。
     *
     * @throws JsonException
     * @throws Throwable
     */
    public function reveal(Request $request, string $conversationId): Response
    {
        Validator::validateJson($request, []);

        $state = $this->messages->reveal($request->requireIdentity()['user_id'], $conversationId);

        return ApiResponse::ok($request, $state);
    }

    /**
     * POST /v1/conversations/{conversationId}/messages/{seq}/recall：撤回本人图文消息。
     * 请求体仅接受空 JSON 对象 {}；seq 为十进制字符串（PG BIGINT，非法 400）。
     * 首次 200 返回 {target_seq, recall_seq}；重复撤回幂等返回同一结果。
     *
     * @throws JsonException
     */
    public function recall(Request $request, string $conversationId, string $seq): Response
    {
        Validator::validateJson($request, []);

        $result = $this->messages->recall(
            $request->requireIdentity()['user_id'],
            $conversationId,
            SeqInput::parsePositive($seq, 'seq'),
        );

        return ApiResponse::ok($request, $result);
    }

    /** @throws JsonException */
    public function media(Request $request, string $conversationId, string $seq): Response
    {
        return ApiResponse::ok($request, $this->messages->media(
            $request->requireIdentity()['user_id'], $conversationId, SeqInput::parsePositive($seq, 'seq'),
        ));
    }

    /**
     * seq / 水位入参：查询串或 JSON 字符串里的合法十进制数，范围 PG BIGINT；
     * 缺省返回 null，数组等非法类型直接 400（杜绝 (string) array 警告变 500）。
     *
     * @throws BusinessException 形状或范围非法时 400
     */
    private static function seqParam(mixed $raw, string $field): ?int
    {
        if ($raw === null) {
            return null;
        }
        if (!is_string($raw)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, "参数 $field 缺失或格式错误", 400);
        }

        return SeqInput::parse($raw, $field);
    }
}
