<?php

declare(strict_types=1);

namespace app\Modules\Identity\Contract;

/**
 * 双向拉黑检查契约（Safety 实现，经组合根注入）。
 *
 * Identity 只依赖本接口，不反向依赖任何 Safety 类型；
 * 未装配实现时（如纯 Identity 测试）由测试桩提供恒为 false 的实现。
 */
interface UserBlockCheckerInterface
{
    /** 双向拉黑判定：任一方向存在拉黑关系即 true */
    public function isMutuallyBlocked(string $userA, string $userB): bool;
}
