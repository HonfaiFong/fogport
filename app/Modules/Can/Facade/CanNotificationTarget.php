<?php

declare(strict_types=1);

namespace app\Modules\Can\Facade;

/**
 * 通知列表校验通过后的可跳转目标（Can → Notification 只读窄出口）。
 *
 * 仅暴露允许客户端用于跳转定位的来源标识，严禁携带作者或共鸣者身份信息。
 */
final readonly class CanNotificationTarget
{
    public function __construct(
        public string $canId,
        public ?string $commentId = null,
    ) {
    }

    /** @return array{can_id: string, comment_id?: string} */
    public function toArray(): array
    {
        return $this->commentId === null
            ? ['can_id' => $this->canId]
            : ['can_id' => $this->canId, 'comment_id' => $this->commentId];
    }
}
