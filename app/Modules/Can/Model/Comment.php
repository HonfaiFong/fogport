<?php

declare(strict_types=1);

namespace app\Modules\Can\Model;

use app\model\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * 评论（comments）。作者身份经 (can_id, author_user_id) 复合关联 can_participants：
 * 评论出站的匿名视图（scoped_token / 分身资料 / 楼主推导）与罐头同源，不在评论表冗余身份列。
 * author_user_id 是指向 Identity users 的跨模块逻辑标识（零外键）。
 *
 * @property string $id
 * @property string $can_id
 * @property string $author_user_id
 * @property string|null $reply_to_id
 * @property string $content
 * @property int $status
 * @property CarbonImmutable $created_at
 *
 * @mixin Builder
 */
final class Comment extends Model
{
    /** 正常：参与 reply_count 计数，完整出站 */
    public const int STATUS_NORMAL = 1;

    /** 众包折叠：占位出站（正文 / 作者为 null），不计入 reply_count */
    public const int STATUS_FOLDED = 2;

    /** 已删除：所有列表排除 */
    public const int STATUS_DELETED = 3;

    protected $table = 'comments';

    /** 保留微秒精度，确保游标 keyset 分页与 PostgreSQL timestamptz 精确对齐 */
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** 表内只有 created_at */
    public const null UPDATED_AT = null;

    protected $fillable = ['id', 'can_id', 'author_user_id', 'reply_to_id', 'content', 'status', 'created_at'];

    protected function casts(): array
    {
        return [
            'status' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** 指定罐头下指定状态的评论 */
    public function scopeOfCan(Builder $query, string $canId): Builder
    {
        return $query->where('can_id', $canId);
    }

    /** 排除已删除（列表与 reply_to 可见性共用） */
    public function scopeNotDeleted(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('status'), '!=', self::STATUS_DELETED);
    }
}
