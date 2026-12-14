<?php

declare(strict_types=1);

namespace app\Modules\Notification\Listener;

use app\Modules\Notification\Service\NotificationService;
use support\Container;
use support\Log;
use Throwable;

/**
 * Can 互动提交后事件监听器（can.commented / can.replied / can.liked）。
 *
 * - 每个事件名绑定独立方法，事件名严格限定通知类型，禁止由载荷指定类型；
 * - 监听器实例在进程内复用，不持有任何请求态属性，每次事件现场经容器解析 NotificationService；
 * - 异常在通知边界独立捕获并脱敏记录（仅事件名、trace_id 与异常类名，绝不记录操作者、去重键或原始载荷），
 *   不中断其他 afterCommit 回调，不让已提交的互动请求误报失败。
 */
final class RecordNotificationOnCanInteraction
{
    public function onCommented(array $event): void
    {
        $recipientId = $event['recipient_id'] ?? null;
        $canId = $event['can_id'] ?? null;
        $commentId = $event['comment_id'] ?? null;
        if (!is_string($recipientId) || !is_string($canId) || !is_string($commentId)) {
            return;
        }

        try {
            Container::get(NotificationService::class)->recordCommented($recipientId, $canId, $commentId);
        } catch (Throwable $e) {
            self::logFailure('can.commented', $e);
        }
    }

    public function onReplied(array $event): void
    {
        $recipientId = $event['recipient_id'] ?? null;
        $canId = $event['can_id'] ?? null;
        $commentId = $event['comment_id'] ?? null;
        $replyToId = $event['reply_to_id'] ?? null;
        if (!is_string($recipientId) || !is_string($canId) || !is_string($commentId) || !is_string($replyToId)) {
            return;
        }

        try {
            Container::get(NotificationService::class)->recordReplied($recipientId, $canId, $commentId, $replyToId);
        } catch (Throwable $e) {
            self::logFailure('can.replied', $e);
        }
    }

    public function onLiked(array $event): void
    {
        $recipientId = $event['recipient_id'] ?? null;
        $canId = $event['can_id'] ?? null;
        $actorId = $event['actor_id'] ?? null;
        if (!is_string($recipientId) || !is_string($canId) || !is_string($actorId)) {
            return;
        }

        try {
            Container::get(NotificationService::class)->recordLiked($recipientId, $canId, $actorId);
        } catch (Throwable $e) {
            self::logFailure('can.liked', $e);
        }
    }

    private static function logFailure(string $eventName, Throwable $e): void
    {
        $traceId = '';
        if (function_exists('request')) {
            $current = request();
            if ($current !== null) {
                $traceId = (string) $current->header('x-trace-id', '');
            }
        }

        try {
            Log::warning('站内通知落库失败', [
                'event' => $eventName,
                'trace_id' => $traceId,
                'exception' => $e::class,
            ]);
        } catch (Throwable) {
            error_log("站内通知落库失败: $eventName");
        }
    }
}
