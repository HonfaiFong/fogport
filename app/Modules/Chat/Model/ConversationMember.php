<?php

declare(strict_types=1);

namespace app\Modules\Chat\Model;

use app\model\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 会话成员（conversation_members）：双方各自的初始身份、真身亮相状态与本人偏好。
 *
 * PK (conversation_id, user_id)；REAL 成员创建即 identity_revealed=true
 * （真身从创建起可见，无系统亮相消息），PERSONA 成员初始脱敏、仅本人可不可逆亮相。
 * persona_id 是指向 Identity 的跨模块逻辑标识（零外键），发送新消息时经 Facade 复核归属。
 * pinned_at / archived_at 是本人维度偏好（互斥，见 ck_conversation_members_pin_archive_mutex）：
 * 只影响本人列表分区与排序，绝不写会话活动时间，也绝不进入对端视图。
 *
 * @property string $conversation_id
 * @property string $user_id
 * @property string $initial_mode
 * @property string|null $persona_id
 * @property bool $identity_revealed
 * @property CarbonImmutable|null $revealed_at
 * @property int $last_read_seq
 * @property CarbonImmutable|null $pinned_at 本人置顶时刻（NULL = 未置顶）
 * @property CarbonImmutable|null $archived_at 本人归档时刻（NULL = 未归档）
 * @property-read int|string $last_seq 随会话联查时选出的 BIGINT 字段
 * @property-read string|null $closed_at 随会话联查时选出的 conversations.closed_at（NULL = 会话开启）
 * @property-read int $close_version 随会话联查时选出的 conversations.close_version
 * @property-read string|null $reopen_requested_by 随会话联查时选出的 conversations.reopen_requested_by
 * @property-read string $source_type 随会话联查时选出的 conversations.source_type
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
        'identity_revealed', 'revealed_at', 'last_read_seq', 'pinned_at', 'archived_at',
    ];

    protected function casts(): array
    {
        return [
            'identity_revealed' => 'boolean',
            'revealed_at' => 'immutable_datetime',
            'last_read_seq' => 'integer',
            'pinned_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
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
     * 本人的未读消息：同一会话内对方发送、本人水位之后的有效图文，已撤回与 SYSTEM_*
     * 控制消息一律不计。谓词是 Message::applyUnreadPredicate 唯一实现（与
     * /conversations/unread-count 汇总共用），禁止 last_seq - last_read_seq 口径。
     * 供列表页 withCount 一次批量统计（(conversation_id, seq) 唯一索引驱动）。
     */
    public function unreadMessages(): HasMany
    {
        return Message::applyUnreadPredicate(
            $this->hasMany(Message::class, 'conversation_id', 'conversation_id'),
            'conversation_members',
        );
    }
}
