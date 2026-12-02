<?php

declare(strict_types=1);

namespace tests\Support;

use app\Modules\Safety\Contract\ReportModerationHandlerInterface;

/**
 * Safety 集成测试用自动处置桩：记录 applyAutoModeration 的调用与返回动作。
 */
final class StubModerationHandler implements ReportModerationHandlerInterface
{
    public bool $auto = true;

    /** @var array<string, string> targetId => 动作（缺省 'SHADOW_HIDDEN'） */
    public array $actions = [];

    /** @var list<string> 被调用过的 targetId（按调用顺序） */
    public array $applied = [];

    public function __construct(public readonly string $sourceType)
    {
    }

    public function supportsAutoModeration(): bool
    {
        return $this->auto;
    }

    public function applyAutoModeration(string $targetId): ?string
    {
        $this->applied[] = $targetId;

        // 用 array_key_exists 区分「显式声明为 null（处置器放弃）」与「未声明（默认 SHADOW_HIDDEN）」
        return array_key_exists($targetId, $this->actions) ? $this->actions[$targetId] : 'SHADOW_HIDDEN';
    }
}
