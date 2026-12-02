<?php

declare(strict_types=1);

namespace app\Modules\Identity\Model;

use app\model\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $user_id
 * @property string $alias_name
 * @property string|null $avatar_code
 * @property string|null $mood_tag
 * @property bool $is_ephemeral
 * @property bool $is_deleted
 * @property Carbon $created_at
 *
 * @mixin Builder
 */
final class Persona extends Model
{
    protected $table = 'personas';

    protected $fillable = ['id', 'user_id', 'alias_name', 'avatar_code', 'mood_tag', 'is_ephemeral', 'is_deleted'];

    protected function casts(): array
    {
        return ['is_ephemeral' => 'boolean', 'is_deleted' => 'boolean', 'created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** 未软删除的分身；软删除记录仍用于历史展示，只有本 Scope 内的分身可操作或计入上限 */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_deleted', false);
    }

    /** 常驻（非一次性）分身；只有常驻分身计入 persona_max_count 上限 */
    public function scopePermanent(Builder $query): Builder
    {
        return $query->where('is_ephemeral', false);
    }

    /** 归属指定用户 */
    public function scopeOwnedBy(Builder $query, string $userId): Builder
    {
        return $query->where('user_id', $userId);
    }
}
