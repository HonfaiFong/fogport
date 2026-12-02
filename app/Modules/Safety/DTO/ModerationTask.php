<?php

declare(strict_types=1);

namespace app\Modules\Safety\DTO;

/**
 * 异步机审任务载荷（moderation-normal 队列消费的数据契约）。
 */
final readonly class ModerationTask
{
    public function __construct(
        public string $targetType,
        public string $targetId,
    ) {
    }
}
