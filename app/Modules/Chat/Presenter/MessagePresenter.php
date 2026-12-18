<?php

declare(strict_types=1);

namespace app\Modules\Chat\Presenter;

use app\Modules\Chat\Model\Message;
use Illuminate\Support\Collection;
use LogicException;
use stdClass;

/**
 * 消息出站白名单：seq / msg_type / body / sender / created_at / recalled（+ 已撤回时的
 * recalled_at / recall_seq）。
 *
 * 隐私红线：sender 只以 SELF / PEER 标识，绝不携带底层用户 / 分身标识或任何
 * 跨场景身份；seq 以十进制字符串出站（JSON 安全整数）。SYSTEM_REVEAL 的 body 为空对象；
 * SYSTEM_RECALL 的 body 只含 {target_seq}。已撤回原行（recalled: true）的 body 恒为空对象、
 * recalled_at / recall_seq 成对出站，绝不泄露原文；POST 幂等重放走 MessageService 同一裁决
 * （已撤回键重放 409 不回正文）。字段结构对全部消息类型统一稳定，老客户端按增量字段兼容。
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
            $recalled = $message->recalled_at !== null;
            $view = [
                'seq' => (string) $message->seq,
                'msg_type' => $message->msg_type,
                'body' => self::renderBody($message),
                'sender' => strtolower($message->sender_user_id) === $viewerId ? 'SELF' : 'PEER',
                'created_at' => $message->created_at?->utc()->toIso8601String(),
                'recalled' => $recalled,
            ];
            if ($recalled) {
                // 撤回占位：原文绝不回传（body 覆写为空对象），撤回时刻与控制 seq 成对出站
                $view['body'] = new stdClass();
                $view['recalled_at'] = $message->recalled_at?->utc()->toIso8601String();
                $view['recall_seq'] = (string) $message->recall_seq;
            }
            $views[] = $view;
        }

        return $views;
    }

    /** body 白名单：SYSTEM_RECALL 只保留 target_seq（十进制字符串），绝不含底层账号 / 分身 / 原文 */
    private static function renderBody(Message $message): stdClass|array
    {
        if ($message->msg_type === Message::TYPE_IMAGE || $message->msg_type === Message::TYPE_VOICE) {
            return array_intersect_key($message->body, array_flip(['media_id', 'width', 'height', 'duration_ms']));
        }
        if ($message->msg_type !== Message::TYPE_SYSTEM_RECALL) {
            return $message->body === [] ? new stdClass() : $message->body;
        }
        $targetSeq = $message->body['target_seq'] ?? null;
        if (!is_string($targetSeq) || !preg_match('/\A[0-9]+\z/', $targetSeq)) {
            throw new LogicException("SYSTEM_RECALL 消息 $message->id 缺失合法 target_seq");
        }

        return ['target_seq' => $targetSeq];
    }
}
