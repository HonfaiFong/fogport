<?php

namespace app\Modules\Identity\Model;

use app\model\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 会话（user_refresh_tokens 表）。id 即 Access Token 的 sid；只存 refresh token 的 SHA-256，不存明文。
 *
 * @property string $id
 * @property string $user_id
 * @property string $token_hash
 * @property string|null $device_id
 * @property Carbon $expires_at
 * @property Carbon|null $revoked_at
 * @property Carbon $created_at
 *
 * @mixin Builder
 */
class UserRefreshToken extends Model
{
    protected $table = 'user_refresh_tokens';

    /** 表内只有 created_at */
    public const null UPDATED_AT = null;

    protected $fillable = ['id', 'user_id', 'token_hash', 'device_id', 'expires_at', 'revoked_at'];

    /** token_hash 永不序列化输出 */
    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * 未吊销且未过期的会话。$now 必须传带偏移的 ISO 字符串（TokenService::dbTime 的产物）：
     * 查询构造器绑定 Carbon 会按不带时区的时间格式化，与应用 / 会话时区可能不一致。
     */
    public function scopeActive(Builder $query, string $now): Builder
    {
        return $query->whereNull('revoked_at')->where('expires_at', '>', $now);
    }
}
