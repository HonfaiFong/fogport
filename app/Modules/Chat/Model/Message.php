<?php

declare(strict_types=1);

namespace app\Modules\Chat\Model;

use app\model\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * 会话消息（messages）。
 *
 * seq 由用户对锁内联读的会话 last_seq + 1 分配（MessageService::appendMessage 唯一写入口）；
 * sender_user_id 经复合外键约束为该会话成员
 * （SYSTEM_REVEAL 的发送者是亮相者本人）。body 是 JSONB：TEXT 为 {text}，
 * SYSTEM_REVEAL 为 {}。client_msg_id 幂等重放键（系统消息为 NULL，唯一索引不约束 NULL）。
 *
 * @property string $id
 * @property string $conversation_id
 * @property int $seq
 * @property string $sender_user_id
 * @property string $msg_type
 * @property array $body
 * @property string|null $client_msg_id
 * @property CarbonImmutable $created_at
 *
 * @mixin Builder
 */
final class Message extends Model
{
    public const string TYPE_TEXT = 'TEXT';

    public const string TYPE_IMAGE = 'IMAGE';

    public const string TYPE_VOICE = 'VOICE';

    public const string TYPE_SYSTEM_REVEAL = 'SYSTEM_REVEAL';

    protected $table = 'messages';

    /** 保留微秒精度，保证消息时间与 timestamptz 列值精确对齐 */
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    public const null UPDATED_AT = null;

    protected $fillable = [
        'id', 'conversation_id', 'seq', 'sender_user_id', 'msg_type', 'body', 'client_msg_id', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'body' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** 指定会话内的消息 */
    public function scopeInConversation(Builder $query, string $conversationId): Builder
    {
        return $query->where('conversation_id', $conversationId);
    }

    /** seq 大于指定值（增量拉取） */
    public function scopeAfterSeq(Builder $query, int $seq): Builder
    {
        return $query->where('seq', '>', $seq);
    }

    /** seq 小于指定值（向更早翻页） */
    public function scopeBeforeSeq(Builder $query, int $seq): Builder
    {
        return $query->where('seq', '<', $seq);
    }
}
