<?php

declare(strict_types=1);

namespace app\Modules\Can\Presenter;

use app\Modules\Can\Model\Can;
use app\Modules\Can\Model\CanParticipant;
use app\Modules\Can\Model\Comment;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use Illuminate\Support\Collection;
use LogicException;

/**
 * 评论出站白名单（批量，与输入同序）：id / reply_to_id / content / status / created_at / author。
 *
 * - FOLDED 占位：正文与作者均为 null，行保留（status=2）；DELETED 在查询层排除；
 * - 引用目标不可见（已折叠 / 已删除 / 作者被读者拉黑）时出站 reply_to_id 归 null；
 * - 作者身份经参加者批量读（组合键 can_id:user_id）+ Identity renderAuthorsBatch，
 *   缺失身份记录 fail closed 抛 LogicException；分身位绝不携带 user_id / persona_id
 *   （renderPersona 白名单），真身评论的守护展示固定关闭，is_op 按是否楼主推导。
 */
final class CommentPresenter
{
    /**
     * @param iterable<Comment> $comments 已经过可见性与拉黑过滤的同一罐头页
     * @param list<string> $blockedPeers 读者的双向拉黑对端（小写）
     * @return list<array>
     */
    public static function renderMany(
        iterable $comments,
        Can $can,
        IdentityFacadeInterface $identity,
        array $blockedPeers,
    ): array {
        return self::renderManyWithCanOwners(
            $comments,
            [$can->id => $can->author_user_id],
            $identity,
            $blockedPeers,
        );
    }

    /**
     * 跨罐批量渲染评论视图（与输入同序；单罐 renderMany 共享同一渲染实现）：
     * - 参加者按 (can_id, author_user_id) 一次批量读，确保不同罐头的分身与 scoped_token 严格隔离；
     * - 引用目标按 (can_id, id) 同罐校验 + STATUS_NORMAL + 对端未双向拉黑，一次批量读；
     * - 作者规格按评论 ID 映射，同罐多条评论互不覆盖；缺失父罐或缺失参加者记录均 fail closed。
     *
     * @param iterable<Comment> $comments 已经过可见性与拉黑过滤的评论页
     * @param array<string, string> $canAuthorIdsByCanId 按 can_id 索引的可见父罐作者 user_id
     * @param list<string> $blockedPeers 读者的双向拉黑对端（小写）
     * @return list<array>
     */
    public static function renderManyWithCanOwners(
        iterable $comments,
        array $canAuthorIdsByCanId,
        IdentityFacadeInterface $identity,
        array $blockedPeers,
    ): array {
        $comments = $comments instanceof Collection ? $comments->all() : (is_array($comments) ? $comments : iterator_to_array($comments));
        if ($comments === []) {
            return [];
        }
        $blocked = array_flip($blockedPeers);

        // 仅非折叠评论需要参加者身份；按 (can_id, author_user_id) 一次批量读，绝不跨罐复用
        $nonFolded = array_values(array_filter(
            $comments,
            static fn (Comment $comment): bool => $comment->status !== Comment::STATUS_FOLDED,
        ));
        $participants = collect();
        if ($nonFolded !== []) {
            $participants = CanParticipant::query()
                ->whereIn('can_id', array_values(array_unique(array_map(static fn (Comment $comment): string => $comment->can_id, $nonFolded))))
                ->whereIn('user_id', array_values(array_unique(array_map(static fn (Comment $comment): string => $comment->author_user_id, $nonFolded))))
                ->get()
                ->keyBy(static fn (CanParticipant $participant): string => $participant->can_id . ':' . $participant->user_id);
        }

        // 引用目标一次批量读：同罐、NORMAL 且作者对读者可见才保留，否则出站 reply_to_id 归 null
        $commentsWithReply = array_values(array_filter(
            $comments,
            static fn (Comment $comment): bool => $comment->reply_to_id !== null,
        ));
        $visibleReplies = [];
        if ($commentsWithReply !== []) {
            $replyCanIds = array_values(array_unique(array_map(static fn (Comment $comment): string => $comment->can_id, $commentsWithReply)));
            $replyIds = array_values(array_unique(array_map(static fn (Comment $comment): string => (string) $comment->reply_to_id, $commentsWithReply)));
            $targets = Comment::query()
                ->whereIn('can_id', $replyCanIds)
                ->whereIn('id', $replyIds)
                ->where('status', Comment::STATUS_NORMAL)
                ->get(['id', 'can_id', 'author_user_id']);
            foreach ($targets as $target) {
                if (!isset($blocked[strtolower($target->author_user_id)])) {
                    $visibleReplies[$target->can_id . ':' . $target->id] = true;
                }
            }
        }

        $specs = [];
        foreach ($nonFolded as $comment) {
            $canAuthorId = $canAuthorIdsByCanId[$comment->can_id]
                ?? throw new LogicException("评论 {$comment->id} 缺失父罐 {$comment->can_id} 归属信息");
            $participant = $participants[$comment->can_id . ':' . $comment->author_user_id]
                ?? throw new LogicException("评论 {$comment->id} 缺失作者身份记录（can_participants）");
            $specs[$comment->id] = ParticipantAuthorSpec::forCommentAuthorByOwner($canAuthorId, $participant);
        }
        $authors = $specs === [] ? [] : $identity->renderAuthorsBatch($specs);

        $views = [];
        foreach ($comments as $comment) {
            $folded = $comment->status === Comment::STATUS_FOLDED;
            $views[] = [
                'id' => $comment->id,
                'reply_to_id' => $comment->reply_to_id !== null && isset($visibleReplies[$comment->can_id . ':' . $comment->reply_to_id])
                    ? $comment->reply_to_id
                    : null,
                'content' => $folded ? null : $comment->content,
                'status' => $comment->status,
                'created_at' => $comment->created_at?->utc()->toIso8601String(),
                'author' => $folded ? null : $authors[$comment->id],
            ];
        }

        return $views;
    }
}
