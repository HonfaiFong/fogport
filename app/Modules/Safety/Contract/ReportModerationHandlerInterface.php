<?php

declare(strict_types=1);

namespace app\Modules\Safety\Contract;

/**
 * 举报自动处置器：把「举报达阈值」翻译成载体自己的内容状态变更。
 *
 * 由 Can / Chat 模块实现并注册到 TargetRegistry。supportsAutoModeration() 为 false 的载体
 * （如 CONVERSATION）只落库等待人工复核，永远不会触发 applyAutoModeration()。
 */
interface ReportModerationHandlerInterface
{
    /** 是否支持众包自动处置（CAN / COMMENT 为 true，CONVERSATION 恒为 false） */
    public function supportsAutoModeration(): bool;

    /**
     * 在举报事务内执行自动处置。返回处置动作：'SHADOW_HIDDEN' / 'FOLDED'；
     * 返回 null 表示无法处置（如内容已被删除），举报保留有效状态等待人工复核。
     */
    public function applyAutoModeration(string $targetId): ?string;
}
