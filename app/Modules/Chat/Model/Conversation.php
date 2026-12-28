<?php

declare(strict_types=1);

namespace app\Modules\Chat\Model;

use app\model\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * 私聊会话（conversations）。
 *
 * source_type/source_id 是指向 Can（罐头 / 评论）的跨模块逻辑标识（零外键）：
 * 来源后续隐藏 / 删除不影响已建会话。pair_key 唯一（来源 + 排序后的真实双方），
 * 同一来源同一对用户幂等复用。last_seq / 末条预览与时间随消息写入同事务推进。
 * 授权（拉黑 / 活跃）一律查 Safety / Identity 的 PG 真值，无本地派生状态列。
 *
 * @property string $id
 * @property string $source_type
 * @property string $source_id
 * @property string $pair_key
 * @property int $last_seq
 * @property string|null $last_msg_preview
 * @property CarbonImmutable $last_msg_at
 * @property string|null $closed_at
 * @property int $close_version
 * @property string|null $reopen_requested_by
 * @property CarbonImmutable $created_at
 *
 * @mixin Builder
 */
final class Conversation extends Model
{
    public const string SOURCE_CAN = 'CAN';

    public const string SOURCE_COMMENT = 'COMMENT';

    public const string SOURCE_FLASH_MATCH = 'FLASH_MATCH';

    public const string SOURCE_PROFILE = 'PROFILE';

    protected $table = 'conversations';

    /** 保留微秒精度，确保游标 keyset 分页与 PostgreSQL timestamptz 精确对齐 */
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    public const null UPDATED_AT = null;

    protected $fillable = [
        'id', 'source_type', 'source_id', 'pair_key', 'last_seq',
        'last_msg_preview', 'last_msg_at', 'created_at',
    ];

    /** 读与最后一次发言写入共用数据库时钟，防止等待锁期间过期。 */
    public function scopeLiveFlash(Builder $query, string $id): Builder
    {
        return $query->where('source_type', self::SOURCE_FLASH_MATCH)
            ->whereRaw("last_msg_at > clock_timestamp() - interval '5 minutes'")
            ->whereNotExists(FlashRequest::query()->where('conversation_id', $id)
                ->whereRaw("disconnect_at <= clock_timestamp() - interval '60 seconds'"));
    }

    protected function casts(): array
    {
        return [
            'last_seq' => 'integer',
            'last_msg_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
