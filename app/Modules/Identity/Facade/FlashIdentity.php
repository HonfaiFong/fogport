<?php

declare(strict_types=1);

namespace app\Modules\Identity\Facade;

use app\Modules\Identity\Model\User;
use app\Modules\Identity\Model\UserRefreshToken;

final class FlashIdentity
{
    public static function eligible(array $sessions, bool $lock = false): bool
    {
        $users = User::query()->whereKey(array_keys($sessions))->whereNull('purge_at')
            ->where('status', User::STATUS_NORMAL)->orderBy('id');
        $tokens = UserRefreshToken::query()->whereIn('id', array_values($sessions))
            ->whereNull('revoked_at')->whereRaw('expires_at > clock_timestamp()')->orderBy('id');
        if ($lock) {
            $users->lockForUpdate();
            $tokens->lockForUpdate();
        }

        return $users->pluck('id')->count() === count($sessions)
            && $tokens->pluck('id', 'user_id')->all() == $sessions;
    }
}
