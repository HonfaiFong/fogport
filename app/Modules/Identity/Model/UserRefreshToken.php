<?php

namespace app\Modules\Identity\Model;

use Illuminate\Support\Carbon;
use app\model\Model;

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
}
