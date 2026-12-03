<?php

declare(strict_types=1);

namespace app\Modules\Chat\Model;

use app\model\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 会话成员（conversation_members）：双方各自的初始身份与真身亮相状态。
 *
 * PK (conversation_id, user_id)；REAL 成员创建即 identity_revealed=true
 * （真身从创建起可见，无系统亮相消息），PERSONA 成员初始脱敏、仅本人可不可逆亮相。
 * persona_id 是指向 Identity 的跨模块逻辑标识（零外键），发送新消息时经 Facade 复核归属。
 *
 * @property string $conversation_id
 * @property string $user_id
 * @property string $initial_mode
 * @property string|null $persona_id
 * @property bool $identity_revealed
 * @property CarbonImmutable|null $revealed_at
 * @property int $last_read_seq
 * @property-read int|string $last_seq 随会话联查时选出的 BIGINT 字段
 *
 * @mixin Builder
 */
final class ConversationMember extends Model
{
    public const string MODE_REAL = 'REAL';

    public const string MODE_PERSONA = 'PERSONA';

    protected $table = 'conversation_members';

    /** 复合主键 (conversation_id, user_id)，无自增 id、无时间列 */
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = null;

    protected $fillable = [
        'conversation_id', 'user_id', 'initial_mode', 'persona_id',
        'identity_revealed', 'revealed_at', 'last_read_seq',
    ];

    protected function casts(): array
    {
        return [
            'identity_revealed' => 'boolean',
            'revealed_at' => 'immutable_datetime',
            'last_read_seq' => 'integer',
        ];
    }

    /** 指定会话的成员行 */
    public function scopeOfConversation(Builder $query, string $conversationId): Builder
    {
        return $query->where('conversation_id', $conversationId);
    }

    /** 指定用户的全部成员行 */
    public function scopeOfUser(Builder $query, string $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    /**
     * 本人的未读消息：同一会话内对方发送、本人水位之后的 TEXT。
     * 供列表页 withCount 一次批量统计（(conversation_id, seq) 唯一索引驱动）。
     */
    public function unreadMessages(): HasMany
    {
        return $this->hasMany(Message::class, 'conversation_id', 'conversation_id')
            ->whereColumn('sender_user_id', '<>', 'conversation_members.user_id')
            ->whereColumn('seq', '>', 'conversation_members.last_read_seq')
            ->where('msg_type', Message::TYPE_TEXT);
    }
}
