<?php

declare(strict_types=1);

namespace app\Modules\Chat\Service;

use app\Modules\Chat\Model\Conversation;
use app\Modules\Chat\Model\ConversationMember;
use app\Modules\Safety\Contract\TargetResolverInterface;
use app\Modules\Safety\DTO\ResolvedTarget;
use Ramsey\Uuid\Uuid;

/**
 * Safety 载体 CONVERSATION 的穿透解析：会话 ID → 举报者视角的底层对端真实用户。
 *
 * 仅校验会话存在与举报者是成员：拉黑后历史仍可举报（保持 Safety 待人工复核），
 * 不做任何拉黑 / 可见性过滤；非成员一律视为目标不存在（null → Safety 侧 404）。
 * display_label 固定为「一条会话」：脱敏，禁止携带内容或对方信息，防反推。
 * CONVERSATION 不注册自动处置器（举报只落库等待人工复核）。
 * 本类无状态，进程内单例复用。
 */
final readonly class ConversationTargetResolver implements TargetResolverInterface
{
    public function resolve(string $targetId, string $actorUserId): ?ResolvedTarget
    {
        $conversationId = strtolower($targetId);
        if (strlen($conversationId) !== 36 || !Uuid::isValid($conversationId)) {
            return null;
        }
        if (!Conversation::query()->whereKey($conversationId)->exists()) {
            return null;
        }
        if (!ConversationMember::query()->scopes(['ofConversation' => [$conversationId], 'ofUser' => [$actorUserId]])->exists()) {
            return null;
        }
        $peer = ConversationMember::query()
            ->scopes(['ofConversation' => [$conversationId]])
            ->where('user_id', '!=', $actorUserId)
            ->first();

        return $peer === null ? null : new ResolvedTarget($peer->user_id, 'CONVERSATION', $conversationId, '一条会话');
    }
}
