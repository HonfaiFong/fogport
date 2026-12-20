<?php

declare(strict_types=1);

namespace app\Modules\Identity\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Identity\Model\User;
use app\Modules\Identity\Model\UserPushDevice;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * 推送设备绑定：按认证会话 sid 原子绑定 (device_id, vendor)，
 * 事务内按 users → user_refresh_tokens → user_push_devices 顺序复核并写入。
 */
final class PushDeviceService
{
    private const array VENDORS = [
        'ios' => ['apns', 'fcm'],
        'android' => ['fcm', 'huawei', 'xiaomi', 'oppo', 'vivo', 'honor'],
    ];

    /**
     * @return array{platform: string, vendor: string, device_id: string}
     * @throws BusinessException 参数非法（400）/ 认证会话无效（401）
     * @noinspection PhpDocMissingThrowsInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。
     */
    public function upsert(
        string $userId,
        string $sessionId,
        string $platform,
        string $vendor,
        string $pushToken,
        string $deviceId,
    ): array {
        if (!isset(self::VENDORS[$platform]) || !in_array($vendor, self::VENDORS[$platform], true)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '推送平台与厂商不匹配', 400);
        }

        $userId = strtolower($userId);
        $sessionId = strtolower($sessionId);
        if (strlen($userId) !== 36 || !Uuid::isValid($userId) || strlen($sessionId) !== 36 || !Uuid::isValid($sessionId)) {
            throw new BusinessException(ErrorCode::TOKEN_REVOKED, '', 401);
        }

        $device = ['platform' => $platform, 'vendor' => $vendor, 'device_id' => $deviceId];

        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        DB::transaction(static function () use ($userId, $sessionId, $device, $pushToken): void {
            // 锁顺序：用户 → 会话 → 设备，避免与退出 / 封禁 / 注销产生交叉锁或竞态残留
            $user = User::query()->whereKey($userId)->lockForUpdate()->first();
            if ($user === null) {
                throw new BusinessException(ErrorCode::TOKEN_REVOKED, '', 401);
            }
            $user->assertNotBanned();
            TokenService::lockActiveSessionForUser($userId, $sessionId);

            UserPushDevice::query()
                ->where('device_id', $device['device_id'])
                ->where('vendor', $device['vendor'])
                ->lockForUpdate()
                ->first(['id']);

            // Eloquent 自动补充 updated_at；保留冲突行的 ID，原子切换设备归属与绑定会话。
            UserPushDevice::query()->upsert($device + [
                'id' => UuidV7::generate(),
                'user_id' => $userId,
                'session_id' => $sessionId,
                'push_token' => $pushToken,
            ], ['device_id', 'vendor'], ['user_id', 'session_id', 'platform', 'push_token', 'updated_at']);
        });

        return $device;
    }

    /** @return list<array{platform: string, vendor: string, push_token: string, device_id: string}> */
    public function listForUser(string $userId): array
    {
        $userId = strtolower($userId);
        if (strlen($userId) !== 36 || !Uuid::isValid($userId)) {
            return [];
        }

        return UserPushDevice::query()
            ->scopes(['deliverable' => [$userId, TokenService::dbTime(CarbonImmutable::now())]])
            ->orderBy('id')
            ->get(['platform', 'vendor', 'push_token', 'device_id'])
            ->toArray();
    }
}
