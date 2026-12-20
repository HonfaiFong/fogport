<?php

namespace app\Modules\Identity\Model;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\model\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * 真身用户（users 表）。
 *
 * trust_score 仅供内部风控；守护者标识仅在真身作者明确开启时由 AuthorPresenter 展示。
 *
 * @property string $id
 * @property string $nickname
 * @property string|null $avatar_media_id
 * @property CarbonImmutable|null $purge_at
 * @property string|null $avatar_key
 * @property string|null $bio
 * @property int|null $gender
 * @property int $trust_score
 * @property bool $is_guardian
 * @property int $status
 * @property string $terms_version
 * @property string $privacy_version
 * @property Carbon $terms_accepted_at
 * @property Carbon $created_at
 * @property Carbon|null $updated_at
 *
 * @mixin Builder
 */
class User extends Model
{
    public const int STATUS_NORMAL = 1;
    public const int STATUS_MUTED = 2;
    public const int STATUS_BANNED = 3;

    protected $table = 'users';

    protected $fillable = [
        'id', 'nickname', 'avatar_key', 'bio', 'gender', 'trust_score', 'is_guardian', 'status',
        'terms_version', 'privacy_version', 'terms_accepted_at',
    ];

    protected function casts(): array
    {
        return [
            'gender' => 'integer',
            'trust_score' => 'integer',
            'is_guardian' => 'boolean',
            'status' => 'integer',
            'purge_at' => 'immutable_datetime',
            'terms_accepted_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function socialIdentities(): HasMany
    {
        return $this->hasMany(UserSocialIdentity::class);
    }

    public function personas(): HasMany
    {
        return $this->hasMany(Persona::class);
    }

    public function refreshTokens(): HasMany
    {
        return $this->hasMany(UserRefreshToken::class);
    }

    public function pushDevices(): HasMany
    {
        return $this->hasMany(UserPushDevice::class);
    }

    /** 未被封禁（状态正常或禁言）：登录、发言等入口的用户侧过滤 */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('purge_at')->whereIn('status', [self::STATUS_NORMAL, self::STATUS_MUTED]);
    }

    /** 封禁阻止登录、刷新与一切受保护请求；禁言（STATUS_MUTED）不影响登录 */
    public function assertNotBanned(): void
    {
        if ($this->status === self::STATUS_BANNED) {
            throw new BusinessException(ErrorCode::ACCOUNT_BANNED, '', 403);
        }
    }
}
