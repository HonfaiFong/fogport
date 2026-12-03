<?php

declare(strict_types=1);

namespace app\Modules\Can\Facade;

use app\Modules\Can\Model\CanParticipant;
use app\Modules\Can\Model\Comment;
use app\Modules\Can\Service\CanService;
use Ramsey\Uuid\Uuid;

/**
 * CanChatFacade：从罐头 / 评论发起私聊的目标解析。
 *
 * 可见性只复用 CanService 的唯一实现（resolveVisibleCan / lockVisibleCan），
 * 不在 Chat 侧重复任何可见性条件。作者的单帖身份取自 can_participants
 * （身份唯一来源）；作者身份记录缺失时按不可解析处理（fail closed）。
 * 持锁复核遵循 Can 写路径锁顺序：父罐 → 评论。
 * 本类无状态，容器装配 singleton。
 */
final readonly class CanChatFacade implements CanChatFacadeInterface
{
    public function __construct(private CanService $cans)
    {
    }

    public function resolveChatTarget(string $sourceType, string $sourceId, string $actorUserId): ?CanChatTarget
    {
        return $this->resolve($sourceType, $sourceId, $actorUserId, locking: false);
    }

    public function lockChatTarget(string $sourceType, string $sourceId, string $actorUserId): ?CanChatTarget
    {
        return $this->resolve($sourceType, $sourceId, $actorUserId, locking: true);
    }

    /** @param 'CAN'|'COMMENT'|string $sourceType 契约字面量（Chat 会话来源），仅支持 CAN / COMMENT */
    private function resolve(string $sourceType, string $sourceId, string $actorUserId, bool $locking): ?CanChatTarget
    {
        $sourceId = strtolower($sourceId);
        if (strlen($sourceId) !== 36 || !Uuid::isValid($sourceId)) {
            return null;
        }

        return match ($sourceType) {
            'CAN' => $this->resolveCan($sourceId, $actorUserId, $locking),
            'COMMENT' => $this->resolveComment($sourceId, $actorUserId, $locking),
            default => null,
        };
    }

    private function resolveCan(string $canId, string $actorUserId, bool $locking): ?CanChatTarget
    {
        $can = $locking
            ? $this->cans->lockVisibleCan($canId, $actorUserId)
            : $this->cans->resolveVisibleCan($canId, $actorUserId);

        return $can === null ? null : self::targetOf('CAN', $canId, $can->author_user_id, $can->id);
    }

    /**
     * 评论目标：作者与身份取自评论行 + 该罐参加者。持锁路径先锁父罐复核可见性，
     * 再在父罐锁下重读评论复核 NORMAL 与作者关系（折叠 / 删除都必须先拿父罐锁，读到的一定一致）。
     * 成员身份查父罐（作者参加者记录以罐为域），来源标识返回评论自身 ID：
     * 同罐同作者的两条评论是两个独立来源，绝不合并复用。
     */
    private function resolveComment(string $commentId, string $actorUserId, bool $locking): ?CanChatTarget
    {
        $comment = Comment::query()->whereKey($commentId)->first();
        if ($comment === null) {
            return null;
        }
        $can = $locking
            ? $this->cans->lockVisibleCan($comment->can_id, $actorUserId)
            : $this->cans->resolveVisibleCan($comment->can_id, $actorUserId);
        if ($can === null) {
            return null;
        }
        if ($locking) {
            // 父罐锁下重读：作者关系与 NORMAL 状态必须仍与预解析一致，否则来源已失效
            $comment = Comment::query()->whereKey($commentId)->first();
        }
        if ($comment->status !== Comment::STATUS_NORMAL) {
            return null;
        }

        return self::targetOf('COMMENT', $commentId, $comment->author_user_id, $can->id);
    }

    /** 依据目标罐头与作者读取其单帖身份（$participantCanId 为参加者记录的罐头域），组装解析结果；身份缺失（理论不可达）fail closed */
    private static function targetOf(string $sourceType, string $sourceId, string $authorUserId, string $participantCanId): ?CanChatTarget
    {
        $participant = CanParticipant::query()->scopes(['ofParticipant' => [$participantCanId, $authorUserId]])->first();
        if ($participant === null) {
            return null;
        }

        return new CanChatTarget($sourceType, $sourceId, $authorUserId, $participant->identity_mode, $participant->persona_id);
    }
}
