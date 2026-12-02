<?php

declare(strict_types=1);

namespace app\Modules\Identity\Model;

use app\model\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * @property string $id
 * @property string $identity_type
 * @property string $identity_hash
 * @property string|null $source_user_id
 * @property string $reason
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $lifted_at
 * @property CarbonImmutable $created_at
 *
 * @mixin Builder
 */
final class BannedIdentityMarker extends Model
{
    protected $table = 'banned_identity_markers';

    /** 保留微秒精度，兼容封禁截止时间的时间精确断言与 merge 语义 */
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** 表内只有 created_at */
    public const null UPDATED_AT = null;

    protected $fillable = [
        'id', 'identity_type', 'identity_hash', 'source_user_id', 'reason', 'expires_at', 'lifted_at', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'lifted_at' => 'immutable_datetime',
        ];
    }

    /** 尚未解封且未过期的封禁标记；expires_at 为 NULL 表示永久 */
    public function scopeActive(Builder $query): Builder
    {
        $now = CarbonImmutable::now()->format('Y-m-d\TH:i:s.uP');

        return $query->whereNull('lifted_at')
            ->where(static fn (Builder $q): Builder => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now));
    }
}
