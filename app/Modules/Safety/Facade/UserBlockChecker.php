<?php

declare(strict_types=1);

namespace app\Modules\Safety\Facade;

use app\Modules\Identity\Contract\UserBlockCheckerInterface;
use app\Modules\Safety\Service\BlockService;

/**
 * Identity 契约 UserBlockCheckerInterface 的 Safety 实现：
 * 公开主页等 Identity 侧入口经它校验双向拉黑，Identity 不反向依赖 Safety 类型。
 * 依赖 BlockService 单例，自身无状态，容器装配 singleton。
 */
final readonly class UserBlockChecker implements UserBlockCheckerInterface
{
    public function __construct(private BlockService $blocks)
    {
    }

    public function isMutuallyBlocked(string $userA, string $userB): bool
    {
        return $this->blocks->isMutuallyBlocked($userA, $userB);
    }
}
