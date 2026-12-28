<?php

declare(strict_types=1);

namespace app\Modules\Notification\Facade;

use app\Modules\Notification\Model\Announcement;
use app\Modules\Notification\Model\AnnouncementRead;
use app\Modules\Notification\Model\Notification;
use app\support\UuidV7;
use Carbon\CarbonImmutable;

final class InboxFacade
{
    public static function publish(string $title, string $content, int $days): string
    {
        $id = UuidV7::generate();
        Announcement::query()->insert([
            'id' => $id, 'title' => $title, 'content' => $content,
            'expires_at' => CarbonImmutable::now()->addDays($days)->toIso8601String(),
        ]);

        return $id;
    }

    public static function purge(string $userId): void
    {
        AnnouncementRead::query()->where('user_id', $userId)->delete();
        Notification::query()->where('user_id', $userId)->delete();
    }
}
