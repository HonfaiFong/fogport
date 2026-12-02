<?php

namespace app\Modules\Can\Listener;

use app\Modules\Can\Model\Comment;
use app\Modules\Can\Service\CanPool;
use support\Container;
use support\Log;
use Throwable;

/**
 * 众包自动处置提交后维护捞罐池（监听 safety.content_auto_moderated）。
 *
 * CAN → SHADOW_HIDDEN：从池中移除；COMMENT → FOLDED：按 PG 当前状态重算父罐投影
 * （reply_count 已随折叠同事务递减，分数衰减相应变化）。
 * 监听器实例在进程内复用，不在属性中缓存请求态；现场经容器解析 CanPool（无状态单例）。
 * 投影失败只记 warning（投影自身已有兜底），不影响主流程（事件在提交后执行）。
 */
final class ProjectPoolOnContentModerated
{
    public function handle(array $event): void
    {
        $targetType = $event['target_type'] ?? null;
        $targetId = $event['target_id'] ?? null;
        if (!is_string($targetType) || !is_string($targetId) || $targetId === '') {
            return;
        }

        try {
            $pool = Container::get(CanPool::class);
            if ($targetType === 'CAN') {
                $pool->projectById($targetId);

                return;
            }
            if ($targetType === 'COMMENT') {
                $comment = Comment::query()->whereKey(strtolower($targetId))->first();
                if ($comment !== null) {
                    $pool->projectById($comment->can_id);
                }
            }
        } catch (Throwable $e) {
            try {
                Log::warning('pool projection on moderation failed', ['target_id' => $targetId, 'exception' => $e::class]);
            } catch (Throwable) {
                error_log('pool projection on moderation failed');
            }
        }
    }
}
