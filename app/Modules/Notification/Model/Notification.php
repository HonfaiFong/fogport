<?php

declare(strict_types=1);

namespace app\Modules\Notification\Model;

use app\model\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * 站内互动通知（notifications）。
 *
 * user_id 是指向 Identity users 的跨模块逻辑标识（零外键）；
 * dedupe_key 与 payload 仅供模块内部去重与权限复核，禁止直接序列化出站。
 *
 * @property string $id
 * @property string $user_id
 * @property string $type
 * @property string $dedupe_key
 * @property array<string, mixed> $payload
 * @property bool $is_read
 * @property CarbonImmutable $created_at
 *
 * @mixin Builder
 */
final class Notification extends Model
{
    public const string TYPE_CAN_COMMENTED = 'CAN_COMMENTED';

    public const string TYPE_COMMENT_REPLIED = 'COMMENT_REPLIED';

    public const string TYPE_CAN_LIKED = 'CAN_LIKED';

    /** 出站占位类型（来源失效 / 折叠 / 拉黑 / 不可见），不落库 */
    public const string TYPE_UNAVAILABLE = 'UNAVAILABLE';

    protected $table = 'notifications';

    /** 保留微秒精度，确保 keyset 游标与 PostgreSQL timestamptz 精确对齐 */
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** 表内只有 created_at */
    public const null UPDATED_AT = null;

    protected $fillable = [
        'id',
        'user_id',
        'type',
        'dedupe_key',
        'payload',
        'is_read',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'is_read' => 'boolean',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** 指定收件人的通知记录 */
    public function scopeForUser(Builder $query, string $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    /** 未读通知（命中部分索引 idx_notifications_user_unread_type） */
    public function scopeUnread(Builder $query): Builder
    {
        return $query->where('is_read', false);
    }
}
