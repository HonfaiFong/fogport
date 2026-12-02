<?php

declare(strict_types=1);

namespace app\Modules\Safety\Service;

use app\Modules\Safety\Contract\ModerationProviderInterface;
use app\Modules\Safety\DTO\ModerationTask;
use app\Modules\Safety\Model\Report;

/**
 * 异步机审 Provider 占位实现：一律判定无违规。
 *
 * 三方内容审核服务接入前，moderation-normal 队列的消费是无操作；
 * 接入后在组合根替换本绑定为真实 Provider。
 */
final class NullModerationProvider implements ModerationProviderInterface
{
    public function inspect(ModerationTask $task): bool
    {
        return false;
    }
}
