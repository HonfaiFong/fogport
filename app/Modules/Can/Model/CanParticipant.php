<?php

declare(strict_types=1);

namespace app\Modules\Can\Model;

use app\model\Model;
use Illuminate\Database\Eloquent\Builder;

/**
 * 单帖身份（can_participants）：同一用户在同一罐头下的稳定匿名标识，帖内身份的唯一来源。
 *
 * PK (can_id, user_id)：首次发言写入一次；scoped_token 同帖稳定、跨帖不同；
 * REAL 时 persona_id 必为 NULL、PERSONA 时必填（CHECK 约束）。
 * 不持久化楼主标记：楼主由 (cans.author_user_id, user_id) 匹配推导。
 *
 * @property string $can_id
 * @property string $user_id
 * @property string $scoped_token
 * @property string $identity_mode
 * @property string|null $persona_id
 *
 * @mixin Builder
 */
final class CanParticipant extends Model
{
    public const string MODE_REAL = 'REAL';

    public const string MODE_PERSONA = 'PERSONA';

    protected $table = 'can_participants';

    /** 复合主键 (can_id, user_id)，无自增 id、无时间列 */
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = null;

    protected $fillable = ['can_id', 'user_id', 'scoped_token', 'identity_mode', 'persona_id'];

    /** 指定罐头下指定用户的身份 */
    public function scopeOfParticipant(Builder $query, string $canId, string $userId): Builder
    {
        return $query->where('can_id', $canId)->where('user_id', $userId);
    }
}
