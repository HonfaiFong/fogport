<?php

declare(strict_types=1);

namespace app\Modules\Safety\Model;

use app\model\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * 双向拉黑关系（user_blocks）。
 *
 * 表的物理主键是 (blocker_user_id, blocked_user_id)，id 另有唯一索引：
 * 按 id 的读取 / 删除安全，但严禁对单条模型 save() 做主键冲突式写入——
 * 写入一律走 BlockService 的 create()，复合主键冲突由 UniqueConstraintViolationException 捕获映射为 409。
 *
 * @property string $id
 * @property string $blocker_user_id
 * @property string $blocked_user_id
 * @property array $source_context
 * @property CarbonImmutable $created_at
 *
 * @mixin Builder
 */
final class UserBlock extends Model
{
    protected $table = 'user_blocks';

    /** 保留微秒精度，确保游标 keyset 分页与 PostgreSQL timestamptz 精确对齐 */
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** 表内只有 created_at */
    public const null UPDATED_AT = null;

    protected $fillable = ['id', 'blocker_user_id', 'blocked_user_id', 'source_context', 'created_at'];

    protected function casts(): array
    {
        return [
            'source_context' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** 发起方为指定用户 */
    public function scopeBlockedBy(Builder $query, string $userId): Builder
    {
        return $query->where('blocker_user_id', $userId);
    }

    /** 与指定用户存在任意方向拉黑关系（查「谁拉黑了我」与批量过滤共用）。OR 必须包在闭包里，防止未来链式 where 被优先级拆散 */
    public function scopeInvolving(Builder $query, string $userId): Builder
    {
        return $query->where(static fn (Builder $q): Builder => $q
            ->where('blocker_user_id', $userId)
            ->orWhere('blocked_user_id', $userId));
    }

    /** 两个用户之间的双向关系判定：a→b 命中复合主键，b→a 命中反向联合索引，单目标 exists 一次查询 */
    public function scopeBetween(Builder $query, string $userA, string $userB): Builder
    {
        return $query->where(static fn (Builder $q): Builder => $q
            ->where(['blocker_user_id' => $userA, 'blocked_user_id' => $userB])
            ->orWhere(static fn (Builder $inner): Builder => $inner
                ->where(['blocker_user_id' => $userB, 'blocked_user_id' => $userA])));
    }
}
