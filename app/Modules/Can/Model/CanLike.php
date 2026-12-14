<?php

declare(strict_types=1);

namespace app\Modules\Can\Model;

use app\model\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * 共鸣（can_likes）。PK (can_id, user_id) 天然防重：重复点赞 / 取消幂等，
 * like_count 只在实际行变更时原子增减。
 *
 * @property string $can_id
 * @property string $user_id
 * @property CarbonImmutable $created_at
 *
 * @mixin Builder
 */
final class CanLike extends Model
{
    protected $table = 'can_likes';

    /** 保留微秒精度，确保我的共鸣 keyset 游标与 PostgreSQL timestamptz 精确对齐 */
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** 复合主键 (can_id, user_id)，无自增 id；表内只有 created_at */
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = null;

    protected $fillable = ['can_id', 'user_id', 'created_at'];

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
        ];
    }

    /** 指定罐头的共鸣 */
    public function scopeOfCan(Builder $query, string $canId): Builder
    {
        return $query->where('can_id', $canId);
    }
}
