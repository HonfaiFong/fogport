<?php

declare(strict_types=1);

namespace app\Modules\Identity\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Identity\Model\UserPushDevice;
use app\support\UuidV7;

final class PushDeviceService
{
    private const array VENDORS = [
        'ios' => ['apns', 'fcm'],
        'android' => ['fcm', 'huawei', 'xiaomi', 'oppo', 'vivo', 'honor'],
    ];

    /** @return array{platform: string, vendor: string, device_id: string} */
    public function upsert(string $userId, string $platform, string $vendor, string $pushToken, string $deviceId): array
    {
        if (!isset(self::VENDORS[$platform]) || !in_array($vendor, self::VENDORS[$platform], true)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '推送平台与厂商不匹配', 400);
        }

        $device = ['platform' => $platform, 'vendor' => $vendor, 'device_id' => $deviceId];
        // Eloquent 自动补充 updated_at；保留冲突行的 ID，原子切换设备归属。
        UserPushDevice::query()->upsert($device + [
            'id' => UuidV7::generate(),
            'user_id' => $userId,
            'push_token' => $pushToken,
        ], ['device_id', 'vendor'], ['user_id', 'platform', 'push_token', 'updated_at']);

        return $device;
    }

    /** @return list<array{platform: string, vendor: string, push_token: string, device_id: string}> */
    public function listForUser(string $userId): array
    {
        return UserPushDevice::query()->where('user_id', $userId)
            ->get(['platform', 'vendor', 'push_token', 'device_id'])->toArray();
    }
}
