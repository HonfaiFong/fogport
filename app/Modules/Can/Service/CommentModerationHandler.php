<?php

declare(strict_types=1);

namespace app\Modules\Can\Service;

use app\Modules\Can\Model\Can;
use app\Modules\Can\Model\Comment;
use app\Modules\Safety\Contract\ReportModerationHandlerInterface;

/**
 * Safety 众包举报达阈值后 COMMENT 载体的自动处置：NORMAL → FOLDED（折叠）。
 *
 * 处置发生在 ReportService / ModerationService 的原举报事务内（本类不开新事务）：
 * 先锁父罐行（Safety 事务内的行锁顺序：父罐 → 评论，与发言写路径一致），再以单条原子
 * UPDATE（带 status 前置条件）折叠评论；仅在实际折叠时同事务原子递减父罐 reply_count
 * （被折叠评论是 NORMAL，计数必 ≥ 1，CHECK 约束不会被触发）。
 * 目标已是 FOLDED / DELETED / 不存在时返回 null，举报保留有效状态等待人工复核。
 * 本类无状态，进程内单例复用。
 */
final class CommentModerationHandler implements ReportModerationHandlerInterface
{
    public function supportsAutoModeration(): bool
    {
        return true;
    }

    public function applyAutoModeration(string $targetId): ?string
    {
        $comment = Comment::query()->whereKey(strtolower($targetId))->first();
        if ($comment === null || $comment->status !== Comment::STATUS_NORMAL) {
            return null;
        }

        // 先锁父罐再动评论（与发言写路径同序），防与并发发言 / 删除交叉；
        // 父罐已删除（或不存在）时目标失效：返回 null，不用已失效目标结案举报
        $can = Can::query()->whereKey($comment->can_id)->lockForUpdate()->first();
        if ($can === null || $can->visibility === Can::VISIBILITY_DELETED) {
            return null;
        }

        $affected = Comment::query()
            ->whereKey($comment->id)
            ->where('status', Comment::STATUS_NORMAL)
            ->update(['status' => Comment::STATUS_FOLDED]);
        if ($affected === 0) {
            return null;
        }

        // 折叠即该楼层退出正常评论数：与折叠同事务精确 -1（父罐行已持锁；reply_count ≥ 1 由 CHECK 兜底，不做 max 掩盖不一致）
        $can->reply_count -= 1;
        $can->save();

        return 'FOLDED';
    }
}
