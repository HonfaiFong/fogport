<?php

declare(strict_types=1);

namespace app\Modules\Can\Facade;

/**
 * 通知列表单条来源校验入参（Notification → Can 只读批量查询）。
 *
 * 仅携带内部规范化来源标识，不包含正文或展示信息。
 */
final readonly class CanNotificationQuery
{
    public function __construct(
        public string $type,
        public string $canId,
        public ?string $commentId = null,
        public ?string $replyToId = null,
        public ?string $actorId = null,
    ) {
    }
}
