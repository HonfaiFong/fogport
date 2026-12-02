<?php

declare(strict_types=1);

namespace app\Modules\Safety\Contract;

use app\Modules\Safety\DTO\ResolvedTarget;

/**
 * 载体解析器：把匿名载体（CAN / COMMENT / CONVERSATION）反查成底层真实用户。
 *
 * 由 Can / Chat 模块实现并在各自的组合根注册到 TargetRegistry；
 * Safety 不感知具体载体表结构。返回 null 表示载体不存在（调用方按 404 处理）。
 */
interface TargetResolverInterface
{
    public function resolve(string $targetId, string $actorUserId): ?ResolvedTarget;
}
