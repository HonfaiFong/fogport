<?php

declare(strict_types=1);

namespace app\Modules\Safety\Service;

use app\Modules\Safety\Model\BannedFingerprint;
use app\support\HmacSigner;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * 设备指纹封禁：HMAC 归档、查询、登记与解封。
 *
 * 与 Identity 的第三方身份封禁标记（banned_identity_markers）职责分离：
 * 设备指纹归 Safety，第三方身份归 Identity。密钥要求 ≥ 32 字节（HmacSigner 调用时强制），
 * 更换密钥会使旧哈希失去匹配能力，需长期稳定保管。
 * 本类无状态（只依赖密钥），进程内单例复用；读写全部通过 Eloquent 模型执行。
 */
final readonly class DeviceFingerprintService
{
    private const string PAYLOAD_PREFIX = 'DEVICE_ID:';

    public function __construct(private string $secret)
    {
    }

    /** 设备标识的归档哈希。原始设备标识永不落库 */
    public function hash(string $deviceId): string
    {
        return HmacSigner::sha256(self::PAYLOAD_PREFIX . $deviceId, $this->secret);
    }

    /** 设备是否命中生效封禁（未解封且未过期；expires_at 为 NULL 表示永久） */
    public function isDeviceBanned(string $deviceId): bool
    {
        return BannedFingerprint::query()
            ->scopes(['active', 'ofType' => [BannedFingerprint::TYPE_DEVICE_ID]])
            ->where('value_hash', $this->hash($deviceId))
            ->exists();
    }

    /**
     * 登记设备封禁：重复登记保留永久封禁或最晚 expires_at。
     * 调用方在事务内调用时遵循「先绑定 / 会话，后封禁标记」的锁顺序；独立调用走单事务。
     */
    public function banDevice(string $deviceId, string $reason, ?CarbonImmutable $expiresAt = null, ?string $sourceUserId = null): void
    {
        $hash = $this->hash($deviceId);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                /** @noinspection PhpUnhandledExceptionInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。 */
                DB::transaction(function () use ($hash, $reason, $expiresAt, $sourceUserId): void {
                    $existing = BannedFingerprint::query()
                        ->scopes(['ofType' => [BannedFingerprint::TYPE_DEVICE_ID]])
                        ->where('value_hash', $hash)
                        ->whereNull('lifted_at')
                        ->lockForUpdate()
                        ->first();

                    if ($existing !== null) {
                        $existing->source_user_id = $sourceUserId;
                        $existing->reason = $reason;
                        $existing->expires_at = self::mergeExpiresAt($existing->expires_at, $expiresAt);
                        $existing->save();

                        return;
                    }

                    BannedFingerprint::query()->create([
                        'id' => UuidV7::generate(),
                        'type' => BannedFingerprint::TYPE_DEVICE_ID,
                        'value_hash' => $hash,
                        'source_user_id' => $sourceUserId,
                        'reason' => $reason,
                        'expires_at' => $expiresAt,
                        'created_at' => CarbonImmutable::now(),
                    ]);
                });

                return;
            } catch (UniqueConstraintViolationException $e) {
                // 并发首次插入同一未解封指纹时，第二次循环命中 lockForUpdate 走更新合并路径
                if ($attempt === 1) {
                    throw $e;
                }
            }
        }
    }

    /** 解封设备：写入 lifted_at；生效标记不存在时不做任何变更 */
    public function liftDeviceBan(string $deviceId): void
    {
        BannedFingerprint::query()
            ->scopes(['active', 'ofType' => [BannedFingerprint::TYPE_DEVICE_ID]])
            ->where('value_hash', $this->hash($deviceId))
            ->update(['lifted_at' => CarbonImmutable::now()->format('Y-m-d\TH:i:s.uP')]);
    }

    private static function mergeExpiresAt(?CarbonImmutable $current, ?CarbonImmutable $incoming): ?CarbonImmutable
    {
        if ($current === null || $incoming === null) {
            return null;
        }

        return $current->greaterThan($incoming) ? $current : $incoming;
    }
}
