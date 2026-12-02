<?php

namespace app\Modules\Identity\Model;

use Illuminate\Support\Carbon;
use app\model\Model;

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
}
