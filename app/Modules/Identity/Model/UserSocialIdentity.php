<?php

namespace app\Modules\Identity\Model;

use app\model\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 第三方登录身份绑定（user_social_identities 表）。
 *
 * openid 是平台返回的稳定用户标识，不是凭据；第三方 access_token 与原始响应不落库。
 *
 * @property string $id
 * @property string $user_id
 * @property string $provider
 * @property string $app_id
 * @property string $openid
 * @property Carbon $created_at
 *
 * @mixin Builder
 */
class UserSocialIdentity extends Model
{
    public const string PROVIDER_WECHAT = 'wechat';
    public const string PROVIDER_QQ = 'qq';

    protected $table = 'user_social_identities';

    /** 表内只有 created_at */
    public const null UPDATED_AT = null;

    protected $fillable = ['id', 'user_id', 'provider', 'app_id', 'openid'];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** 按平台三元组（provider + app_id + openid）定位唯一绑定 */
    public function scopeForIdentity(Builder $query, string $provider, string $appId, string $openid): Builder
    {
        return $query->where('provider', $provider)->where('app_id', $appId)->where('openid', $openid);
    }
}
