<?php

declare(strict_types=1);

namespace app\Modules\Can\Facade;

use app\Modules\Can\Service\CanPool;
use app\Modules\Media\Facade\MediaFacade;
use Illuminate\Support\Facades\DB;
use support\Redis;

final class CanDeletionFacade
{
    public static function purge(string $userId): void
    {
        DB::table('cans as c')->join('can_participants as p', 'p.can_id', '=', 'c.id')
            ->whereColumn('p.user_id', 'c.author_user_id')->where('p.identity_mode', 'REAL')
            ->where('c.author_user_id', $userId)->select(['c.id', 'c.sea_id'])
            ->chunkById(100, static function ($rows) {
                foreach ($rows as $can) {
                    DB::transaction(static function () use ($can) {
                        if (!DB::table('cans')->where('id', $can->id)->lockForUpdate()->first()) {
                            return;
                        }
                        DB::table('comments')->where('can_id', $can->id)->whereNotNull('reply_to_id')->update(['reply_to_id' => null]);
                        foreach (['comments', 'can_likes', 'can_participants'] as $table) {
                            DB::table($table)->where('can_id', $can->id)->delete();
                        }
                        MediaFacade::release('CAN_IMAGE', $can->id);
                        DB::table('cans')->where('id', $can->id)->delete();
                    });
                    Redis::connection()->command('zRem', [CanPool::poolKey($can->sea_id), $can->id]);
                }
            }, 'c.id', 'id');
    }
}
