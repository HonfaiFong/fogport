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
        $comments = $comments instanceof Collection ? $comments->all() : (is_array($comments) ? $comments : iterator_to_array($comments));
        if ($comments === []) {
            return [];
        }
        $blocked = array_flip($blockedPeers);

        // 批量读作者身份（组合键 can_id + author_user_id；评论作者必然已是本罐参加者）
        $participants = CanParticipant::query()
            ->where('can_id', $can->id)
            ->whereIn('user_id', array_map(static fn (Comment $comment): string => $comment->author_user_id, $comments))
            ->get()
            ->keyBy(static fn (CanParticipant $participant): string => $participant->can_id . ':' . $participant->user_id);

        // 引用目标一次批量读：NORMAL 且作者对读者可见才保留，否则出站 reply_to_id 归 null
        $replyIds = array_values(array_unique(array_filter(
            array_map(static fn (Comment $comment): ?string => $comment->reply_to_id, $comments),
            static fn (?string $id): bool => $id !== null,
        )));
        $visibleReplies = collect();
        if ($replyIds !== []) {
            $visibleReplies = Comment::query()->scopes(['ofCan' => [$can->id]])
                ->whereIn('id', $replyIds)
                ->where('status', Comment::STATUS_NORMAL)
                ->get(['id', 'author_user_id'])
                ->filter(static fn (Comment $target): bool => !isset($blocked[strtolower($target->author_user_id)]))
                ->pluck('id')
                ->flip();
        }

        $specs = [];
        foreach ($comments as $comment) {
            if ($comment->status === Comment::STATUS_FOLDED) {
                continue;
            }
            $participant = $participants[$comment->can_id . ':' . $comment->author_user_id]
                ?? throw new LogicException("评论 {$comment->id} 缺失作者身份记录（can_participants）");
            $specs[$comment->id] = ParticipantAuthorSpec::forCommentAuthor($can, $participant);
        }
        $authors = $specs === [] ? [] : $identity->renderAuthorsBatch($specs);

        $views = [];
        foreach ($comments as $comment) {
            $folded = $comment->status === Comment::STATUS_FOLDED;
            $views[] = [
                'id' => $comment->id,
                'reply_to_id' => $comment->reply_to_id !== null && $visibleReplies->has($comment->reply_to_id)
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
