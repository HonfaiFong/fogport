<?php

declare(strict_types=1);

namespace tests\Support;

use app\Modules\Safety\Contract\TargetResolverInterface;
use app\Modules\Safety\DTO\ResolvedTarget;

/**
 * Safety 集成测试用载体解析桩：内存映射 targetId → 底层真实用户。
 */
final class StubTargetResolver implements TargetResolverInterface
{
    /** @var array<string, string> targetId => ownerUserId */
    public array $targets = [];

    /** @var array<string, string> targetId => displayLabel（缺省用通用脱敏标签） */
    public array $labels = [];

    public function __construct(public readonly string $sourceType)
    {
    }

    public function add(string $targetId, string $ownerUserId, ?string $label = null): self
    {
        $this->targets[$targetId] = $ownerUserId;
        if ($label !== null) {
            $this->labels[$targetId] = $label;
        }

        return $this;
    }

    public function resolve(string $targetId, string $actorUserId): ?ResolvedTarget
    {
        $owner = $this->targets[$targetId] ?? null;
        if ($owner === null) {
            return null;
        }

        return new ResolvedTarget($owner, $this->sourceType, $targetId, $this->labels[$targetId] ?? "测试{$this->sourceType}载体");
    }
}
