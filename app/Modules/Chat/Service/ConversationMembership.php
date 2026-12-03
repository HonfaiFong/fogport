<?php

declare(strict_types=1);

namespace app\Modules\Chat\Service;

use app\Modules\Chat\Model\ConversationMember;

/**
 * 双人会话的成员视角：本人与对端的成员行（只读上下文，供消息端点授权与渲染）。
 */
final readonly class ConversationMembership
{
    public function __construct(
        public ConversationMember $member,
        public ConversationMember $peer,
    ) {
    }
}
