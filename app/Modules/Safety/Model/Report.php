<?php

declare(strict_types=1);

namespace app\Modules\Safety\Model;

use app\model\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * 举报记录（reports）。weight 是举报者信任分的落库快照，不随后续信任分变化回溯。
 *
 * @property string $id
 * @property string $reporter_id
 * @property string $target_type
 * @property string $target_id
 * @property string $target_user_id
 * @property string $reason
 * @property int $weight
 * @property int $status
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $updated_at
 *
 * @mixin Builder
 */
final class Report extends Model
{
    /** 有效举报：参与阈值权重累计 */
    public const int STATUS_PENDING = 1;

    /** 已随自动处置结案：不再参与权重累计 */
    public const int STATUS_CLOSED = 2;

    public const string TARGET_CAN = 'CAN';
    public const string TARGET_COMMENT = 'COMMENT';
    public const string TARGET_CONVERSATION = 'CONVERSATION';

    public const string REASON_YP = 'YP';
    public const string REASON_HARASSMENT = 'HARASSMENT';
    public const string REASON_AD = 'AD';
    public const string REASON_PORN = 'PORN';

    protected $table = 'reports';

    protected $fillable = [
        'id', 'reporter_id', 'target_type', 'target_id', 'target_user_id', 'reason', 'weight', 'status',
        'created_at', 'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'weight' => 'integer',
            'status' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** 参与权重累计的有效举报 */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    /** 指定载体的全部举报 */
    public function scopeForTarget(Builder $query, string $targetType, string $targetId): Builder
    {
        return $query->where('target_type', $targetType)->where('target_id', $targetId);
    }
}
