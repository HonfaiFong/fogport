<?php

declare(strict_types=1);

namespace app\Modules\Chat\Enum;

/**
 * 会话列表分区（GET /conversations?folder=）：
 * inbox 只返回非归档且非置顶的可见会话；archive 只返回本人已归档的可见会话。
 * 两个分区均按既有 (last_msg_at DESC, id DESC) 活动顺序分页，游标域绑定
 * chat:inbox:{digest} / chat:archive:{digest}，与旧列表、置顶列表完全隔离。
 */
enum ConversationFolder: string
{
    case Inbox = 'inbox';

    case Archive = 'archive';
}
