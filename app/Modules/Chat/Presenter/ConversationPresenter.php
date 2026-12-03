<?php

declare(strict_types=1);

namespace app\Modules\Chat\Presenter;

use app\Modules\Chat\Model\Conversation;
use app\Modules\Chat\Model\ConversationMember;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use Illuminate\Support\Collection;
use LogicException;

/**
 * 会话出站白名单：id / source_type / last_msg_preview / last_msg_at /
 * unread_count / peer（经 Identity renderConversationPeersBatch 批量白名单渲染）/
 * me（本人成员的初始身份与已读水位）。
 *
 * 隐私红线：对端未亮真身时 peer 只含 mode/display_name/avatar_code/mood_tag，
 * 绝不携带底层 user_id / persona_id / 跨场景标识；本人成员行可以携带自己的 persona_id。
 */
final class ConversationPresenter
{
    /**
     * 批量渲染一页会话视图（与输入同序）。
     *
     * @param Collection<int, Conversation> $conversations 会话页（按最近活动排序）
     * @param array<string, ConversationMember> $mineRows 本人成员行，键为会话 ID（含 unread_messages_count）
     * @param array<string, ConversationMember> $peerRows 对端成员行，键为会话 ID
     * @return list<array>
     */
    public static function renderMany(Collection $conversations, array $mineRows, array $peerRows, IdentityFacadeInterface $identity): array
    {
        if ($conversations->isEmpty()) {
            return [];
        }

        // 对端视图一次批量渲染（真身 / 分身资料各至多一次查询）
        $specs = [];
        foreach ($conversations as $conversation) {
            $peerRow = $peerRows[$conversation->id] ?? throw new LogicException("会话 $conversation->id 缺失对端成员");
            $specs[$conversation->id] = [
                'revealed' => $peerRow->identity_revealed,
                'user_id' => $peerRow->user_id,
                'persona_id' => $peerRow->persona_id,
            ];
        }
        $peerViews = $identity->renderConversationPeersBatch($specs);

        $views = [];
        foreach ($conversations as $conversation) {
            $mineRow = $mineRows[$conversation->id] ?? throw new LogicException("会话 $conversation->id 缺失本人成员行");
            $views[] = [
                'id' => $conversation->id,
                'source_type' => $conversation->source_type,
                'last_seq' => (string) $conversation->last_seq,
                'last_msg_preview' => $conversation->last_msg_preview,
                'last_msg_at' => $conversation->last_msg_at?->utc()->toIso8601String(),
                'unread_count' => (int) ($mineRow->unread_messages_count ?? 0),
                'peer' => $peerViews[$conversation->id],
                'me' => [
                    'mode' => $mineRow->initial_mode,
                    'persona_id' => $mineRow->persona_id,
                    'revealed' => $mineRow->identity_revealed,
                    'last_read_seq' => (string) $mineRow->last_read_seq,
                ],
            ];
        }

        return $views;
    }
}
