<?php

declare(strict_types=1);

namespace app\Modules\Identity\Model;

use app\model\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 设备与推送厂商的当前账号归属，只记录最近一次上报时间。
 *
 * @property string $id
 * @property string $user_id
 * @property string $platform
 * @property string $vendor
 * @property string $push_token
 * @property string $device_id
 * @property Carbon $updated_at
 *
 * @mixin Builder
 */
final class UserPushDevice extends Model
{
    protected $table = 'user_push_devices';

    /** 表内只有 updated_at */
    public const null CREATED_AT = null;

    protected $fillable = ['id', 'user_id', 'platform', 'vendor', 'push_token', 'device_id', 'updated_at'];

    protected function casts(): array
    {
        return ['updated_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
