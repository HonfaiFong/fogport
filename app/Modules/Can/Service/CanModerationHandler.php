<?php

declare(strict_types=1);

namespace app\Modules\Can\Service;

use app\Modules\Can\Model\Can;
use app\Modules\Safety\Contract\ReportModerationHandlerInterface;

/**
 * Safety 众包举报达阈值后 CAN 载体的自动处置：PUBLIC → SHADOW_HIDDEN（众包暗隐藏）。
 *
 * 处置发生在 ReportService / ModerationService 的原举报事务内，这里用单条原子
 * UPDATE（带 visibility 前置条件）表达「状态迁移仅从 PUBLIC 出发」：目标已是
 * SHADOW_HIDDEN / PRIVATE / DELETED 时返回 null（举报保留有效状态等待人工复核）。
 * 本类无状态（纯 Eloquent 单语句），进程内单例复用。
 */
final class CanModerationHandler implements ReportModerationHandlerInterface
{
    public function supportsAutoModeration(): bool
    {
        return true;
    }

    public function applyAutoModeration(string $targetId): ?string
    {
        $affected = Can::query()
            ->whereKey(strtolower($targetId))
            ->where('visibility', Can::VISIBILITY_PUBLIC)
            ->update(['visibility' => Can::VISIBILITY_SHADOW_HIDDEN]);

        return $affected > 0 ? 'SHADOW_HIDDEN' : null;
    }
}
