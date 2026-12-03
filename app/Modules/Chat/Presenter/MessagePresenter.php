<?php

declare(strict_types=1);

namespace app\Modules\Chat\Presenter;

use app\Modules\Chat\Model\Message;
use Illuminate\Support\Collection;
use stdClass;

/**
 * 消息出站白名单：seq / msg_type / body / sender / created_at。
 *
 * 隐私红线：sender 只以 SELF / PEER 标识，绝不携带底层用户 / 分身标识或任何
 * 跨场景身份；seq 以十进制字符串出站（JSON 安全整数）。SYSTEM_REVEAL 的 body 为空对象。
 */
final class MessagePresenter
{
    /**
     * 批量渲染一页消息视图（与输入同序）。
     *
     * @param iterable<Message> $messages
     * @return list<array>
     */
    public static function renderMany(iterable $messages, string $viewerId): array
    {
        $messages = $messages instanceof Collection ? $messages->all() : (is_array($messages) ? $messages : iterator_to_array($messages));
        $viewerId = strtolower($viewerId);

        $views = [];
        foreach ($messages as $message) {
            $views[] = [
                'seq' => (string) $message->seq,
                'msg_type' => $message->msg_type,
                'body' => $message->body === [] ? new stdClass() : $message->body,
                'sender' => strtolower($message->sender_user_id) === $viewerId ? 'SELF' : 'PEER',
                'created_at' => $message->created_at?->utc()->toIso8601String(),
            ];
        }

        return $views;
    }
}
