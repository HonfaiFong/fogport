<?php

declare(strict_types=1);

namespace app\Modules\Notification\Controller;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Notification\Service\NotificationService;
use app\support\ApiResponse;
use app\support\Http\JsonInput;
use app\support\Http\Validator;
use JsonException;
use Ramsey\Uuid\Uuid;
use support\Request;
use support\Response;

/**
 * 站内互动通知接口：全部需要登录态，收件人始终取自登录态，禁止任意 user_id 参数。
 */
final class NotificationController
{
    private const int MAX_LIMIT = 50;

    private const int MAX_READ_IDS = 100;

    public function __construct(private readonly NotificationService $notifications)
    {
    }

    /**
     * GET /v1/notifications?limit=&cursor=
     *
     * @throws JsonException
     */
    public function index(Request $request): Response
    {
        self::rejectUnknownQuery($request, ['limit', 'cursor']);

        $limit = 20;
        $limitParam = $request->get('limit');
        if ($limitParam !== null) {
            $parsed = filter_var($limitParam, FILTER_VALIDATE_INT);
            if ($parsed === false || $parsed < 1 || $parsed > self::MAX_LIMIT) {
                throw new BusinessException(ErrorCode::INVALID_PARAM, '参数 limit 缺失或格式错误', 400);
            }
            $limit = $parsed;
        }

        $cursor = $request->get('cursor');
        if ($cursor !== null && !is_string($cursor)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '参数 cursor 缺失或格式错误', 400);
        }

        return ApiResponse::ok(
            $request,
            $this->notifications->listForUser(
                $request->requireIdentity()['user_id'],
                $limit,
                $cursor === '' ? null : $cursor,
            ),
        );
    }

    /**
     * GET /v1/notifications/unread-count
     *
     * @throws JsonException
     */
    public function unreadCount(Request $request): Response
    {
        self::rejectUnknownQuery($request);

        return ApiResponse::ok($request, $this->notifications->unreadCount($request->requireIdentity()['user_id']));
    }

    /**
     * POST /v1/notifications/read：{"ids":["uuid", ...]}，1–100 个 UUID；未知 / 他人 / 已读均无副作用。
     *
     * @throws JsonException
     */
    public function read(Request $request): Response
    {
        self::rejectUnknownQuery($request);
        $body = JsonInput::body($request);
        JsonInput::rejectUnknownFields($body, ['ids']);

        $rawIds = $body['ids'] ?? null;
        if (!is_array($rawIds) || !array_is_list($rawIds) || $rawIds === [] || count($rawIds) > self::MAX_READ_IDS) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '参数 ids 缺失或格式错误', 400);
        }

        $normalized = [];
        foreach ($rawIds as $id) {
            if (!is_string($id) || strlen($id) !== 36 || !Uuid::isValid($id)) {
                throw new BusinessException(ErrorCode::INVALID_PARAM, '参数 ids 缺失或格式错误', 400);
            }
            $normalized[] = strtolower($id);
        }

        $this->notifications->markRead($request->requireIdentity()['user_id'], array_values(array_unique($normalized)));

        return ApiResponse::ok($request);
    }

    /**
     * POST /v1/notifications/read-all：空 JSON 对象 {}。
     *
     * @throws JsonException
     */
    public function readAll(Request $request): Response
    {
        self::rejectUnknownQuery($request);
        Validator::validateJson($request, []);

        $this->notifications->markAllRead($request->requireIdentity()['user_id']);

        return ApiResponse::ok($request);
    }

    /** @param list<string> $allowed 允许的 URL 查询参数白名单 */
    private static function rejectUnknownQuery(Request $request, array $allowed = []): void
    {
        $query = $request->get();
        if (is_array($query)) {
            JsonInput::rejectUnknownFields($query, $allowed);
        }
    }
}
