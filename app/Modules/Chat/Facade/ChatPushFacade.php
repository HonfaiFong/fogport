<?php

declare(strict_types=1);

namespace app\Modules\Chat\Facade;

use app\Modules\Chat\Model\Message;
use app\Modules\Safety\Facade\SafetyFacadeInterface;

final readonly class ChatPushFacade
{
    public function __construct(private SafetyFacadeInterface $safety)
    {
    }

    public function recipient(string $id): ?string
    {
        $row = Message::query()->join('conversations as c', 'c.id', '=', 'messages.conversation_id')
            ->join('conversation_members as peer', 'peer.conversation_id', '=', 'c.id')
            ->where('messages.id', $id)->whereNull('messages.recalled_at')
            ->whereIn('msg_type', [Message::TYPE_TEXT, Message::TYPE_IMAGE, Message::TYPE_VOICE])
            ->where('c.source_type', '!=', 'FLASH_MATCH')->whereNull('c.closed_at')
            ->whereColumn('peer.user_id', '!=', 'messages.sender_user_id')
            ->whereColumn('peer.last_read_seq', '<', 'messages.seq')
            ->first(['peer.user_id', 'messages.sender_user_id']);

        return $row && !$this->safety->isMutuallyBlocked($row->user_id, $row->sender_user_id) ? $row->user_id : null;
    }
}
