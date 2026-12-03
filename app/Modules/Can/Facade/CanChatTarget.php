<?php

declare(strict_types=1);

namespace app\Modules\Can\Facade;

/**
 * 从罐头 / 评论发起私聊的目标解析结果（Can 对 Chat 的窄出口）。
 *
 * targetUserId 是底层真实作者；initialMode / personaId 是该作者在此内容下的
 * 单帖身份（can_participants 唯一来源），直接作为会话成员的初始身份。
 */
final readonly class CanChatTarget
{
    public function __construct(
        public string $sourceType,
        public string $sourceId,
        public string $targetUserId,
        public string $initialMode,
        public ?string $personaId,
    ) {
    }
}
