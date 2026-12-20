<?php

declare(strict_types=1);

namespace app\Modules\Chat\Model;

use app\model\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * 会话消息（messages）。
 *
 * seq 由用户对锁内联读的会话 last_seq + 1 分配（MessageService::appendMessage 唯一写入口）；
 * sender_user_id 经复合外键约束为该会话成员
 * （SYSTEM_REVEAL / SYSTEM_RECALL 的发送者是操作者本人）。body 是 JSONB：TEXT 为 {text}，
 * SYSTEM_REVEAL 为 {}，SYSTEM_RECALL 为 {target_seq}。client_msg_id 幂等重放键（客户端消息
 * TEXT / IMAGE / VOICE 必带，系统控制消息为 NULL，唯一索引不约束 NULL）。
 * recalled_at / recall_seq 成对标记撤回原行（仅 TEXT / IMAGE 可撤回，recalled_at 非空时
 * 原文 body 落库清空为 {}，出站绝不泄露原文）；recall_seq 指向同会话的 SYSTEM_RECALL 控制消息。
 *
 * @property string $id
 * @property string $conversation_id
 * @property int $seq
 * @property string $sender_user_id
 * @property string $msg_type
 * @property array $body
 * @property string|null $client_msg_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $recalled_at 撤回时刻（NULL = 未撤回）
 * @property int|string|null $recall_seq 撤回控制消息的 seq（与 recalled_at 成对）
 *
 * @mixin Builder
 */
final class Message extends Model
{
    public const string TYPE_TEXT = 'TEXT';

    public const string TYPE_IMAGE = 'IMAGE';

    public const string TYPE_VOICE = 'VOICE';

    public const string TYPE_SYSTEM_REVEAL = 'SYSTEM_REVEAL';

    public const string TYPE_SYSTEM_RECALL = 'SYSTEM_RECALL';

    protected $table = 'messages';

    /** 保留微秒精度，保证消息时间与 timestamptz 列值精确对齐 */
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    public const null UPDATED_AT = null;

    protected $fillable = [
        'id', 'conversation_id', 'seq', 'sender_user_id', 'msg_type', 'body', 'client_msg_id', 'created_at',
        'recalled_at', 'recall_seq',
    ];

    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'body' => 'array',
            'created_at' => 'immutable_datetime',
            'recalled_at' => 'immutable_datetime',
            'recall_seq' => 'integer',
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

    /**
     * 有效未读谓词（逐会话 unread_count 与 /conversations/unread-count 汇总的唯一事实来源）：
     * 对方发送、seq 大于本人水位、TEXT / IMAGE 白名单（IMAGE 为 M9 前向兼容）、未撤回。
     * 调用方负责把本表与本人成员行放进同一查询；$memberSource 是本人成员行表引用
     * （提供 user_id / last_read_seq 列，如关联里的 conversation_members、聚合里的 mine 别名）。
     * 禁止 last_seq - last_read_seq 口径，禁止第二套谓词实现（见 docs/specs/05-chat.md）。
     *
     * @param HasMany|Builder|QueryBuilder $query
     *        Eloquent 关联或 DB::table 聚合（二者均支持 whereColumn 链式调用，原样返回）
     */
    public static function applyUnreadPredicate(HasMany|Builder|QueryBuilder $query, string $memberSource): HasMany|Builder|QueryBuilder
    {
        return $query
            ->whereColumn('sender_user_id', '<>', "$memberSource.user_id")
            ->whereColumn('seq', '>', "$memberSource.last_read_seq")
            ->whereIn('msg_type', [self::TYPE_TEXT, self::TYPE_IMAGE, self::TYPE_VOICE])
            ->whereNull('recalled_at');
    }
}
