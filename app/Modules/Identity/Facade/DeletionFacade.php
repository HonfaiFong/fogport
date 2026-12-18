<?php

declare(strict_types=1);

namespace app\Modules\Identity\Facade;

use Illuminate\Support\Facades\DB;

final class DeletionFacade
{
    public static function pending(): array
    {
        return DB::table('account_deletions')->whereNull('completed_at')->orderBy('user_id')->limit(50)->pluck('user_id')->all();
    }

    public static function finalized(array $ids): array
    {
        return DB::table('account_deletions')->whereIn('user_id', $ids)->pluck('user_id')->all();
    }

    public static function complete(string $id): void
    {
        DB::table('account_deletions')->where('user_id', $id)->update(['completed_at' => DB::raw('CURRENT_TIMESTAMP')]);
    }
}
