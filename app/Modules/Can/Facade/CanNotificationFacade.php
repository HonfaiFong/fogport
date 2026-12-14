<?php

declare(strict_types=1);

namespace app\Modules\Can\Facade;

use app\Modules\Can\Model\Can;
use app\Modules\Can\Model\Comment;
use app\Modules\Can\Service\CanService;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use Ramsey\Uuid\Uuid;

/**
 * CanNotificationFacade：通知列表来源可见性与双向拉黑的只读批量裁决。
 *
 * 每页最多 3 次有界查询（双向拉黑集合 + 批量罐头 + 批量评论），零 N+1；
 * 罐头可见性复用 CanService::isVisibleWithBlockedSet 唯一条件集，避免条件漂移。
 * 本类无状态，容器装配 singleton。
 */
final readonly class CanNotificationFacade implements CanNotificationFacadeInterface
{
    public function __construct(private SafetyFacadeInterface $safety)
    {
    }

    public function resolveNotificationTargetsBatch(string $viewerId, array $queries): array
    {
        if ($queries === []) {
            return [];
        }

        $viewerId = strtolower($viewerId);
        $canIds = [];
        $commentIds = [];
        foreach ($queries as $query) {
            if (($canId = self::normalizeUuid($query->canId)) !== null) {
                $canIds[$canId] = true;
            }
            if (($commentId = self::normalizeUuid($query->commentId)) !== null) {
                $commentIds[$commentId] = true;
            }
            if (($replyToId = self::normalizeUuid($query->replyToId)) !== null) {
                $commentIds[$replyToId] = true;
            }
        }

        $blockedSet = array_flip($this->safety->getMutuallyBlockedUserIds($viewerId));

        /** @var array<string, Can> $cans */
        $cans = $canIds === []
            ? []
            : Can::query()
                ->whereKey(array_keys($canIds))
                ->get(['id', 'author_user_id', 'visibility'])
                ->keyBy('id')
                ->all();

        /** @var array<string, Comment> $comments */
        $comments = $commentIds === []
            ? []
            : Comment::query()
                ->whereKey(array_keys($commentIds))
                ->get(['id', 'can_id', 'author_user_id', 'reply_to_id', 'status'])
                ->keyBy('id')
                ->all();

        $results = [];
        foreach ($queries as $notificationId => $query) {
            $results[$notificationId] = self::resolveOne($viewerId, $query, $blockedSet, $cans, $comments);
        }

        return $results;
    }

    /**
     * @param array<string, int> $blockedSet 双向拉黑用户集合（小写 UUID 键）
     * @param array<string, Can> $cans
     * @param array<string, Comment> $comments
     */
    private static function resolveOne(
        string $viewerId,
        CanNotificationQuery $query,
        array $blockedSet,
        array $cans,
        array $comments,
    ): ?CanNotificationTarget {
        $canId = self::normalizeUuid($query->canId);
        if ($canId === null) {
            return null;
        }
        $can = $cans[$canId] ?? null;
        if ($can === null || !CanService::isVisibleWithBlockedSet($can, $viewerId, $blockedSet)) {
            return null;
        }

        return match ($query->type) {
            'CAN_COMMENTED' => self::resolveCanCommented($viewerId, $can, $canId, $query, $blockedSet, $comments),
            'COMMENT_REPLIED' => self::resolveCommentReplied($viewerId, $canId, $query, $blockedSet, $comments),
            'CAN_LIKED' => self::resolveCanLiked($viewerId, $can, $canId, $query, $blockedSet),
            default => null,
        };
    }

    /**
     * @param array<string, int> $blockedSet
     * @param array<string, Comment> $comments
     */
    private static function resolveCanCommented(
        string $viewerId,
        Can $can,
        string $canId,
        CanNotificationQuery $query,
        array $blockedSet,
        array $comments,
    ): ?CanNotificationTarget {
        if (strtolower($can->author_user_id) !== $viewerId) {
            return null;
        }
        $commentId = self::normalizeUuid($query->commentId);
        if ($commentId === null) {
            return null;
        }
        $comment = $comments[$commentId] ?? null;
        if ($comment === null
            || strtolower($comment->can_id) !== $canId
            || $comment->status !== Comment::STATUS_NORMAL
            || $comment->reply_to_id !== null) {
            return null;
        }
        $commentAuthor = strtolower($comment->author_user_id);
        if ($commentAuthor === $viewerId || isset($blockedSet[$commentAuthor])) {
            return null;
        }

        return new CanNotificationTarget($canId, $commentId);
    }

    /**
     * @param array<string, int> $blockedSet
     * @param array<string, Comment> $comments
     */
    private static function resolveCommentReplied(
        string $viewerId,
        string $canId,
        CanNotificationQuery $query,
        array $blockedSet,
        array $comments,
    ): ?CanNotificationTarget {
        $commentId = self::normalizeUuid($query->commentId);
        $replyToId = self::normalizeUuid($query->replyToId);
        if ($commentId === null || $replyToId === null) {
            return null;
        }
        $comment = $comments[$commentId] ?? null;
        if ($comment === null
            || strtolower($comment->can_id) !== $canId
            || $comment->status !== Comment::STATUS_NORMAL
            || strtolower((string) $comment->reply_to_id) !== $replyToId) {
            return null;
        }
        $commentAuthor = strtolower($comment->author_user_id);
        if ($commentAuthor === $viewerId || isset($blockedSet[$commentAuthor])) {
            return null;
        }

        // 校验引用目标存在、同罐、正常且归属当前收件人
        $replyTarget = $comments[$replyToId] ?? null;
        if ($replyTarget === null
            || strtolower($replyTarget->can_id) !== $canId
            || $replyTarget->status !== Comment::STATUS_NORMAL
            || strtolower($replyTarget->author_user_id) !== $viewerId) {
            return null;
        }

        return new CanNotificationTarget($canId, $commentId);
    }

    /**
     * @param array<string, int> $blockedSet
     */
    private static function resolveCanLiked(
        string $viewerId,
        Can $can,
        string $canId,
        CanNotificationQuery $query,
        array $blockedSet,
    ): ?CanNotificationTarget {
        if (strtolower($can->author_user_id) !== $viewerId) {
            return null;
        }
        $actorId = self::normalizeUuid($query->actorId);
        if ($actorId === null || $actorId === $viewerId || isset($blockedSet[$actorId])) {
            return null;
        }

        return new CanNotificationTarget($canId, null);
    }

    private static function normalizeUuid(?string $id): ?string
    {
        if ($id === null) {
            return null;
        }
        $normalized = strtolower($id);

        return strlen($normalized) === 36 && Uuid::isValid($normalized) ? $normalized : null;
    }
}
