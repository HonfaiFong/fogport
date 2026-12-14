<?php

declare(strict_types=1);

namespace app\Modules\Notification\Presenter;

use app\Modules\Can\Facade\CanNotificationTarget;
use app\Modules\Notification\Model\Notification;

/**
 * 通知列表出站白名单。
 *
 * 严禁直接序列化 Notification 模型：dedupe_key、原始 payload、actor_id、user_id 永不出站；
 * 来源校验未通过时仅输出通用占位（type=UNAVAILABLE, available=false），不含 target。
 */
final class NotificationPresenter
{
    /**
     * 批量渲染一页通知（保留输入顺序）。
     *
     * @param iterable<Notification> $notifications
     * @param array<string, CanNotificationTarget|null> $targets 以通知 ID 为键的可跳转目标
     * @return list<array<string, mixed>>
     */
    public static function renderMany(iterable $notifications, array $targets): array
    {
        $views = [];
        foreach ($notifications as $notification) {
            $target = $targets[$notification->id] ?? null;
            $createdAt = $notification->created_at?->utc()->toIso8601String();
            if ($target === null) {
                $views[] = [
                    'id' => $notification->id,
                    'type' => Notification::TYPE_UNAVAILABLE,
                    'created_at' => $createdAt,
                    'is_read' => $notification->is_read,
                    'available' => false,
                ];
                continue;
            }

            $views[] = [
                'id' => $notification->id,
                'type' => $notification->type,
                'created_at' => $createdAt,
                'is_read' => $notification->is_read,
                'available' => true,
                'target' => $target->toArray(),
            ];
        }

        return $views;
    }
}
