<?php

declare(strict_types=1);

namespace app\Modules\Notification\Facade;

use app\Modules\Notification\Model\Notification;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class InboxFacade
{
    public static function publish(string $title, string $content, int $days): string
    {
        $id = UuidV7::generate();
        DB::table('announcements')->insert([
            'id' => $id, 'title' => $title, 'content' => $content,
            'expires_at' => CarbonImmutable::now()->addDays($days),
        ]);

        return $id;
    }

    public static function purge(string $userId): void
    {
        DB::table('announcement_reads')->where('user_id', $userId)->delete();
        Notification::query()->where('user_id', $userId)->delete();
    }
}
