<?php

declare(strict_types=1);

namespace app\Modules\Identity\Facade;

use app\Modules\Identity\Model\UserPushDevice;
use app\Modules\Identity\Model\UserRefreshToken;

final class PushDeviceFacade
{
    public static function hasActiveSession(string $user, array $sessions): bool
    {
        return $sessions !== [] && UserRefreshToken::query()->whereKey($sessions)
            ->where('user_id', $user)->whereNull('revoked_at')->whereRaw('expires_at > CURRENT_TIMESTAMP')->exists();
    }

    public static function remove(string $userId, array $device): void
    {
        UserPushDevice::query()->where('user_id', $userId)
            ->where('device_id', $device['device_id'])->where('vendor', $device['vendor'])
            ->where('push_token', $device['push_token'])->delete();
    }
}
