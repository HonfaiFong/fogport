<?php

declare(strict_types=1);

namespace app\Modules\Notification\Service;

use app\exception\BusinessException;
use app\Modules\Can\Facade\CanNotificationFacadeInterface;
use app\Modules\Can\Facade\CanNotificationQuery;
use app\Modules\Notification\Model\Notification;
use app\Modules\Notification\Presenter\NotificationPresenter;
use app\support\KeysetCursor;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use JsonException;
use Ramsey\Uuid\Uuid;
use support\Log;
use Throwable;
use Webman\RedisQueue\Redis;

/**
 * 站内互动通知核心服务：幂等落库、keyset 列表（批量可见性校验）、分类未读统计与条件已读更新。
 *
 * - 写入幂等：单条原子 insertOrIgnore（依赖 UNIQUE(user_id, dedupe_key)），不先查后写、不覆盖 is_read；
 *   仅实际新增或实际改变未读状态时在提交后投递最多一个 notification-realtime 任务。
 * - 列表分页：按 (created_at DESC, id DESC) 复用 KeysetCursor（绑定本人摘要域，不暴露明文 user_id）；
 *   整页一次批量向 CanNotificationFacadeInterface 校验目标可见性，失效项返回通用占位。
 * - 本类无状态（不持有请求态或连接），容器装配 singleton。
 */
final readonly class NotificationService
{
    public function __construct(private CanNotificationFacadeInterface $canNotifications)
    {
    }

    /**
     * 记录直接评论通知（CAN_COMMENTED）；冲突忽略返回 null，新增成功返回通知 ID
     * @throws JsonException
     */
    public function recordCommented(string $recipientId, string $canId, string $commentId): ?string
    {
        $recipientId = self::normalizeUuid($recipientId);
        $canId = self::normalizeUuid($canId);
        $commentId = self::normalizeUuid($commentId);
        if ($recipientId === null || $canId === null || $commentId === null) {
            return null;
        }

        return $this->insertIdempotent(
            $recipientId,
            Notification::TYPE_CAN_COMMENTED,
            "comment:$commentId",
            ['can_id' => $canId, 'comment_id' => $commentId],
        );
    }

    /**
     * 记录评论回复通知（COMMENT_REPLIED）；与直接评论共用 comment: 去重命名空间
     * @throws JsonException
     */
    public function recordReplied(string $recipientId, string $canId, string $commentId, string $replyToId): ?string
    {
        $recipientId = self::normalizeUuid($recipientId);
        $canId = self::normalizeUuid($canId);
        $commentId = self::normalizeUuid($commentId);
        $replyToId = self::normalizeUuid($replyToId);
        if ($recipientId === null || $canId === null || $commentId === null || $replyToId === null) {
            return null;
        }

        return $this->insertIdempotent(
            $recipientId,
            Notification::TYPE_COMMENT_REPLIED,
            "comment:$commentId",
            ['can_id' => $canId, 'comment_id' => $commentId, 'reply_to_id' => $replyToId],
        );
    }

    /**
     * 记录共鸣通知（CAN_LIKED）；同一操作者对同一罐头终身最多一次
     * @throws JsonException
     */
    public function recordLiked(string $recipientId, string $canId, string $actorId): ?string
    {
        $recipientId = self::normalizeUuid($recipientId);
        $canId = self::normalizeUuid($canId);
        $actorId = self::normalizeUuid($actorId);
        if ($recipientId === null || $canId === null || $actorId === null || $recipientId === $actorId) {
            return null;
        }

        return $this->insertIdempotent(
            $recipientId,
            Notification::TYPE_CAN_LIKED,
            "like:$canId:$actorId",
            ['can_id' => $canId, 'actor_id' => $actorId],
        );
    }

    /**
     * 通知列表：按 (created_at DESC, id DESC) keyset 分页，整页一次批量校验来源可见性。
     *
     * @return array{items: list<array<string, mixed>>, next_cursor: ?string}
     * @throws BusinessException 游标非法或跨用户复用 400
     * @throws JsonException
     */
    public function listForUser(string $viewerId, int $limit = 20, ?string $cursor = null): array
    {
        $viewerId = strtolower($viewerId);
        $limit = min(max($limit, 1), 50);
        $scope = 'notification:' . self::viewerDigest($viewerId);

        $query = Notification::query()->scopes(['forUser' => [$viewerId]]);
        if ($cursor !== null) {
            [$since, $sinceId] = KeysetCursor::decode($cursor, $scope);
            $query->where(static function ($q) use ($since, $sinceId): void {
                $q->where('created_at', '<', $since)
                    ->orWhere(static fn ($inner) => $inner
                        ->where('created_at', $since)
                        ->where('id', '<', $sinceId));
            });
        }

        /** @var Collection<int, Notification> $rows */
        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        /** @var Collection<int, Notification> $page */
        $page = $rows->take($limit);

        $targets = $this->targets($viewerId, $page);

        return [
            'items' => NotificationPresenter::renderMany($page, $targets),
            'next_cursor' => $hasMore ? self::encodeCursor($page->last(), $scope) : null,
        ];
    }

    public function pushRecipient(string $id): ?string
    {
        $row = Notification::query()->whereKey($id)->where('is_read', false)->first();

        return $row && isset($this->targets($row->user_id, [$row])[$id]) ? $row->user_id : null;
    }

    private function targets(string $viewerId, iterable $page): array
    {
        $queries = [];
        foreach ($page as $notification) {
            $payload = $notification->payload;
            $queries[$notification->id] = new CanNotificationQuery(
                type: $notification->type,
                canId: is_string($payload['can_id'] ?? null) ? $payload['can_id'] : '',
                commentId: is_string($payload['comment_id'] ?? null) ? $payload['comment_id'] : null,
                replyToId: is_string($payload['reply_to_id'] ?? null) ? $payload['reply_to_id'] : null,
                actorId: is_string($payload['actor_id'] ?? null) ? $payload['actor_id'] : null,
            );
        }

        return $queries === [] ? [] : $this->canNotifications->resolveNotificationTargetsBatch($viewerId, $queries);
    }

    /**
     * 未读数分类统计（按原始收件类型在 PG 直接分组，命中未读部分索引，含失效占位）。
     *
     * @return array{total: int, comments: int, replies: int, likes: int}
     */
    public function unreadCount(string $viewerId): array
    {
        $viewerId = strtolower($viewerId);
        $counts = Notification::query()
            ->scopes(['forUser' => [$viewerId], 'unread'])
            ->selectRaw('type, COUNT(*) AS cnt')
            ->groupBy('type')
            ->pluck('cnt', 'type');

        $comments = (int) ($counts[Notification::TYPE_CAN_COMMENTED] ?? 0);
        $replies = (int) ($counts[Notification::TYPE_COMMENT_REPLIED] ?? 0);
        $likes = (int) ($counts[Notification::TYPE_CAN_LIKED] ?? 0);

        return [
            'total' => $comments + $replies + $likes,
            'comments' => $comments,
            'replies' => $replies,
            'likes' => $likes,
        ];
    }

    /**
     * 单条或批量标为已读：仅更新本人未读匹配项，未知 / 他人 / 已读 ID 均无副作用。
     * 实际发生未读→已读变更时，提交后投递一条在线刷新任务。
     *
     * @param list<string> $ids 已校验且归一化的通知 UUID 列表（1–100 个）
     * @noinspection PhpDocMissingThrowsInspection 事务底层异常交全局异常处理器。
     */
    public function markRead(string $viewerId, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $viewerId = strtolower($viewerId);

        /** @noinspection PhpUnhandledExceptionInspection 事务异常由全局异常处理器接管。 */
        DB::transaction(static function () use ($viewerId, $ids): void {
            $updated = Notification::query()
                ->scopes(['forUser' => [$viewerId], 'unread'])
                ->whereIn('id', $ids)
                ->update(['is_read' => true]);
            if ($updated === 0) {
                return;
            }

            // 以本次匹配到的本人记录之一作为在线刷新定位 ID（消费者查本表裁决频道归属）
            self::dispatchRealtimeAfterReadUpdate($viewerId, $ids);
        });
    }

    /**
     * 全部标为已读：单条条件 UPDATE 按语句快照仅更新本人当前未读记录，期间新提交的通知保持未读。
     * 实际发生变更时提交后投递一条在线刷新任务。
     *
     * @noinspection PhpDocMissingThrowsInspection 事务底层异常交全局异常处理器。
     */
    public function markAllRead(string $viewerId): void
    {
        $viewerId = strtolower($viewerId);

        /** @noinspection PhpUnhandledExceptionInspection 事务异常由全局异常处理器接管。 */
        DB::transaction(static function () use ($viewerId): void {
            $updated = Notification::query()
                ->scopes(['forUser' => [$viewerId], 'unread'])
                ->update(['is_read' => true]);
            if ($updated === 0) {
                return;
            }

            self::dispatchRealtimeAfterReadUpdate($viewerId);
        });
    }

    /** @param list<string>|null $ids 限定本次已读匹配的 ID 集合；null 表示全量已读 */
    private static function dispatchRealtimeAfterReadUpdate(string $viewerId, ?array $ids = null): void
    {
        $query = Notification::query()
            ->scopes(['forUser' => [$viewerId]])
            ->where('is_read', true);
        if ($ids !== null) {
            $query->whereIn('id', $ids);
        }
        $locatorId = $query->orderByDesc('created_at')->orderByDesc('id')->value('id');
        if (is_string($locatorId)) {
            self::dispatchRealtime($locatorId);
        }
    }

    /**
     * 单条原子幂等插入：ON CONFLICT DO NOTHING 不覆盖已读状态，仅实际新增时投递在线刷新。
     *
     * @param array<string, string> $payload
     * @throws JsonException
     */
    private function insertIdempotent(string $userId, string $type, string $dedupeKey, array $payload): ?string
    {
        $id = UuidV7::generate();
        $now = CarbonImmutable::now();

        $inserted = Notification::query()->insertOrIgnore([
            'id' => $id,
            'user_id' => $userId,
            'type' => $type,
            'dedupe_key' => $dedupeKey,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'is_read' => false,
            'created_at' => (new Notification)->fromDateTime($now),
        ]);
        if ($inserted === 0) {
            return null;
        }

        DB::afterCommit(static fn () => PushDispatchService::enqueue(['kind' => 'notification', 'id' => $id]));
        self::dispatchRealtime($id);

        return $id;
    }

    /**
     * 提交后投递实时刷新任务：只携带 notification_id；WS / 凭据 / 快速队列关闭时不入队避免积压；
     * 投递失败仅记 warning，不影响已落库的通知状态。
     */
    private static function dispatchRealtime(string $notificationId): void
    {
        DB::afterCommit(static function () use ($notificationId): void {
            try {
                $push = config('plugin.webman.push.app');
                if (!$push || !$push['enable'] || $push['app_key'] === '' || $push['app_secret'] === '') {
                    return;
                }
                if (!config('process.consumer_fast.enable')) {
                    return;
                }
                if (Redis::send(NotificationRealtimeService::QUEUE, ['notification_id' => $notificationId]) === false) {
                    Log::warning('notification-realtime 投递失败', ['reason' => 'client_rejected']);
                }
            } catch (Throwable $e) {
                try {
                    Log::warning('notification-realtime 投递失败', ['exception' => $e::class]);
                } catch (Throwable) {
                    error_log('notification-realtime 投递失败');
                }
            }
        });
    }

    private static function normalizeUuid(string $id): ?string
    {
        $normalized = strtolower($id);

        return strlen($normalized) === 36 && Uuid::isValid($normalized) ? $normalized : null;
    }

    /** 游标查询域：登录者 UUID 摘要（避免 base64 游标携带明文用户标识） */
    private static function viewerDigest(string $viewerId): string
    {
        return substr(hash('sha256', $viewerId), 0, 16);
    }

    /** @throws JsonException */
    private static function encodeCursor(Notification $notification, string $scope): string
    {
        return KeysetCursor::encode($notification->created_at?->utc()->format('Y-m-d\TH:i:s.uP'), $notification->id, $scope);
    }
}
