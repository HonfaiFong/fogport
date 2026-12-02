<?php

declare(strict_types=1);

namespace tests\Support;

use app\Modules\Identity\Contract\UserBlockCheckerInterface;

/**
 * Identity 测试用双向拉黑检查桩：恒为 false。
 *
 * Identity 服务级测试不依赖 Safety 模块与 Redis；
 * Safety 的真实实现（UserBlockChecker）只在走容器装配的 HTTP 边界测试中生效。
 */
final class StubBlockChecker implements UserBlockCheckerInterface
{
    public function isMutuallyBlocked(string $userA, string $userB): bool
    {
        return false;
    }
}
