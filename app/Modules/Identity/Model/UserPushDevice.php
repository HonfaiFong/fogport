<?php

declare(strict_types=1);

namespace app\Modules\Identity\Model;

use app\model\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 设备与推送厂商的当前账号及会话归属，只记录最近一次上报时间。
 *
 * @property string $id
 * @property string $user_id
 * @property string|null $session_id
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

    protected $fillable = ['id', 'user_id', 'session_id', 'platform', 'vendor', 'push_token', 'device_id', 'updated_at'];

    protected function casts(): array
    {
        return ['updated_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(UserRefreshToken::class, 'session_id');
    }

    /**
     * 仅返回账号活跃且所绑会话仍属于该用户且未吊销 / 未过期的设备行；
     * 存量未绑定会话（session_id IS NULL）的老行必须重新绑定后才可投递。
     *
     * @noinspection PhpMethodParametersCountMismatchInspection,PhpPossiblePolymorphicInvocationInspection
     * scope 按 relation 目标模型解析（UserRefreshToken::scopeActive 带 $now），泛型 Builder 形参上无法区分同名 scope
     */
    public function scopeDeliverable(Builder $query, string $userId, string $now): Builder
    {
        return $query->where('user_id', $userId)
            ->whereNotNull('session_id')
            ->whereHas('user', static fn (Builder $q): Builder => $q->active())
            ->whereHas('session', static fn (Builder $q): Builder => $q->where('user_id', $userId)->active($now));
    }
}
