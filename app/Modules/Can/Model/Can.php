<?php

declare(strict_types=1);

namespace app\Modules\Can\Model;

use app\model\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * 罐头（cans）。
 *
 * 作者身份（真身 / 分身、persona_id、单帖 scoped_token）的唯一来源是 can_participants；
 * 本表只保留 author_user_id 作归属与过滤，楼主由 (author_user_id, participants.user_id) 推导。
 * author_user_id 是指向 Identity users 的跨模块逻辑标识（零外键），不做外键级联。
 * updated_at 由 Eloquent 维护，供捞罐池「近期变更」增量修复使用。
 *
 * @property string $id
 * @property int $sea_id
 * @property string $author_user_id
 * @property string $content
 * @property string $visibility
 * @property bool $allow_comment
 * @property bool $show_guardian
 * @property int $reply_count
 * @property int $like_count
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $updated_at
 *
 * @mixin Builder
 */
final class Can extends Model
{
    public const string VISIBILITY_PUBLIC = 'PUBLIC';

    public const string VISIBILITY_PRIVATE = 'PRIVATE';

    public const string VISIBILITY_SHADOW_HIDDEN = 'SHADOW_HIDDEN';

    public const string VISIBILITY_DELETED = 'DELETED';

    protected $table = 'cans';

    /** 保留微秒精度，确保游标 keyset 分页与 PostgreSQL timestamptz 精确对齐 */
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected $fillable = [
        'id', 'sea_id', 'author_user_id', 'content', 'media_items', 'visibility',
        'allow_comment', 'show_guardian', 'reply_count', 'like_count', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'media_items' => 'array',
            'sea_id' => 'integer',
            'allow_comment' => 'boolean',
            'show_guardian' => 'boolean',
            'reply_count' => 'integer',
            'like_count' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** 指定情绪之海 */
    public function scopeInSea(Builder $query, int $seaId): Builder
    {
        return $query->where('sea_id', $seaId);
    }

    /**
     * 对指定读者可见的范围（数据库侧粗过滤）：排除已删除，非本人只见 PUBLIC。
     * PRIVATE / SHADOW_HIDDEN 仅本人可见；双向拉黑过滤在服务层按批量拉黑集合做，保持候选原序。
     */
    public function scopeVisibleTo(Builder $query, string $viewerId): Builder
    {
        return $query->where($this->qualifyColumn('visibility'), '!=', self::VISIBILITY_DELETED)
            ->where(fn (Builder $q): Builder => $q
                ->where($this->qualifyColumn('visibility'), self::VISIBILITY_PUBLIC)
                ->orWhere($this->qualifyColumn('author_user_id'), $viewerId));
    }
}
