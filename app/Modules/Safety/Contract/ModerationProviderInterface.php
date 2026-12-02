<?php

declare(strict_types=1);

namespace app\Modules\Safety\Contract;

use app\Modules\Safety\DTO\ModerationTask;

/**
 * 异步机审 Provider：对异步队列投递的载体做内容安全判定。
 *
 * 当前三方审核服务未接入，组合根绑定 NullModerationProvider（一律判定无违规）。
 * 接入后实现本接口并替换绑定；inspect() 会在队列消费进程内被调用，允许耗时外部 I/O。
 */
interface ModerationProviderInterface
{
    /** 判定载体是否违规；true 表示违规，触发自动处置并结案相关举报 */
    public function inspect(ModerationTask $task): bool;
}
