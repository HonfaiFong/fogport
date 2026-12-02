<?php

declare(strict_types=1);

namespace app\Modules\Can\Model;

use app\model\Model;
use Illuminate\Database\Eloquent\Builder;

/**
 * 情绪之海（seas）。SMALLINT 正 ID 的运营配置数据，不是用户内容实体，
 * 因此是全站唯一使用自增风格数字主键的业务表（覆盖基类的 UUIDv7 约定）。
 *
 * @property int $id
 * @property string $slug
 * @property string $name
 * @property string|null $warning_banner
 * @property bool $allow_real_only
 * @property int $sort_order
 *
 * @mixin Builder
 */
final class Sea extends Model
{
    protected $table = 'seas';

    /** 覆盖基类：SMALLINT 固定枚举主键，由部署配置写入，应用从不自增生成 */
    protected $keyType = 'int';

    public $incrementing = false;

    /** 表没有时间列 */
    public $timestamps = false;

    protected $fillable = ['id', 'slug', 'name', 'warning_banner', 'allow_real_only', 'sort_order'];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'allow_real_only' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /** 列表顺序：sort_order 升序，同序按 id */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }
}
