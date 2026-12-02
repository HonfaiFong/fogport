<?php

namespace app\Modules\Identity\Model;

use Illuminate\Support\Carbon;
use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\model\Model;

/**
 * 真身用户（users 表）。
 *
 * trust_score / is_guardian 属于风控内部字段，任何对外响应都不得出现（出站统一走 ProfilePresenter 白名单）。
 *
 * @property string $id
 * @property string $nickname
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
            'terms_accepted_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** 封禁阻止登录、刷新与一切受保护请求；禁言（STATUS_MUTED）不影响登录 */
    public function assertNotBanned(): void
    {
        if ($this->status === self::STATUS_BANNED) {
            throw new BusinessException(ErrorCode::ACCOUNT_BANNED, '', 403);
        }
    }
}
