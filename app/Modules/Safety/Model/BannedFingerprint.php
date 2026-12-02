<?php

declare(strict_types=1);

namespace app\Modules\Safety\Model;

use app\model\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * 设备指纹封禁标记（banned_fingerprints）。value_hash 只存 HMAC-SHA256 归档，原始设备标识不落库。
 *
 * @property string $id
 * @property string $type
 * @property string $value_hash
 * @property string|null $source_user_id
 * @property string $reason
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $lifted_at
 * @property CarbonImmutable $created_at
 *
 * @mixin Builder
 */
final class BannedFingerprint extends Model
{
    protected $table = 'banned_fingerprints';

    public const string TYPE_DEVICE_ID = 'DEVICE_ID';

    /** 保留微秒精度，避免 expires_at / created_at 截断 */
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** 表内只有 created_at */
    public const null UPDATED_AT = null;

    protected $fillable = [
        'id', 'type', 'value_hash', 'source_user_id', 'reason', 'expires_at', 'lifted_at', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'lifted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** 尚未解封且未过期的封禁标记；expires_at 为 NULL 表示永久 */
    public function scopeActive(Builder $query): Builder
    {
        $now = CarbonImmutable::now()->format('Y-m-d\TH:i:s.uP');

        return $query->whereNull('lifted_at')
            ->where(static fn (Builder $q): Builder => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now));
    }

    /** 指定类型的指纹 */
    public function scopeOfType(Builder $query, string $type): Builder
    {
        return $query->where('type', $type);
    }
}
