<?php

declare(strict_types=1);

namespace app\Modules\Can\Facade;

use app\Modules\Can\Model\Can;
use app\Modules\Can\Model\CanLike;
use app\Modules\Can\Model\CanParticipant;
use app\Modules\Can\Model\Comment;
use app\Modules\Can\Model\PendingPoolRemoval;
use app\Modules\Can\Service\CanPool;
use app\Modules\Media\Facade\MediaFacade;
use Illuminate\Support\Facades\DB;
use support\Redis;

final class CanDeletionFacade
{
    public static function purge(string $userId): void
    {
        Can::query()->from('cans as c')->join('can_participants as p', 'p.can_id', '=', 'c.id')
            ->whereColumn('p.user_id', 'c.author_user_id')->where('p.identity_mode', 'REAL')
            ->where('c.author_user_id', $userId)->select(['c.id', 'c.sea_id'])
            ->chunkById(100, static function ($rows) {
                foreach ($rows as $can) {
                    DB::transaction(static function () use ($can) {
                        if (!Can::query()->where('id', $can->id)->lockForUpdate()->first()) {
                            return;
                        }
                        Comment::query()->where('can_id', $can->id)->whereNotNull('reply_to_id')->update(['reply_to_id' => null]);
                        Comment::query()->where('can_id', $can->id)->delete();
                        CanLike::query()->where('can_id', $can->id)->delete();
                        CanParticipant::query()->where('can_id', $can->id)->delete();
                        MediaFacade::release('CAN_IMAGE', $can->id);
                        PendingPoolRemoval::query()->insert(['can_id' => $can->id, 'sea_id' => $can->sea_id]);
                        Can::query()->where('id', $can->id)->delete();
                    });
                }
            }, 'c.id', 'id');
    }

    public static function flushRemovals(): void
    {
        foreach (PendingPoolRemoval::query()->limit(500)->get() as $pending) {
            if (Redis::connection()->command('zRem', [CanPool::poolKey($pending->sea_id), $pending->can_id]) === false) {
                throw new \RuntimeException('捞罐池移除失败');
            }
            $pending->delete();
        }
    }
}
