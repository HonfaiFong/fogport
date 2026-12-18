<?php

declare(strict_types=1);

namespace app\support\Realtime;

use Random\RandomException;
use Webman\Push\Server;

/** 收窄 webman/push 1.1.1 的客户端入口，订阅、心跳与发布继续由插件处理。 */
final class PushServer extends Server
{
    public function onMessage($connection, $data): void
    {
        $message = json_decode($data, true);
        $event = $message['event'] ?? null;
        if ($event === 'pusher:ping') {
            foreach (array_keys($connection->channels) as $name) {
                Presence::heartbeat($name, $connection->socketID);
            }
            parent::onMessage($connection, $data);
            return;
        }

        $channel = $message['data']['channel'] ?? null;
        if (!in_array($event, ['pusher:subscribe', 'pusher:unsubscribe'], true)
            || !is_string($channel)
            || !str_starts_with($channel, 'private-user-')
        ) {
            $connection->send($this->error(null, 'Unsupported event or channel'));
            return;
        }

        parent::onMessage($connection, $data);
    }

    public function subscribePrivateChannel($connection, $channel): void
    {
        // 上游按消息累加计数，重复订阅只应确认现有订阅。
        if (!isset($connection->channels[$channel])) {
            parent::subscribePrivateChannel($connection, $channel);
            Presence::subscribe($channel, $connection->socketID);
        }
    }

    public function unsubscribePrivateChannel($connection, $channel): void
    {
        if (isset($connection->channels[$channel])) {
            parent::unsubscribePrivateChannel($connection, $channel);
            Presence::heartbeat($channel, $connection->socketID, true);
        }
    }

    public function onClose($connection): void
    {
        try {
            foreach (array_keys($connection->channels ?? []) as $channel) {
                Presence::heartbeat($channel, $connection->socketID, true);
            }
        } finally {
            parent::onClose($connection);
        }
    }

    protected function error($code, $message): string
    {
        // 上游错误会带出该连接可用的签名。
        return parent::error($code, str_starts_with($message, 'Received invalid Auth') ? 'Received invalid Auth' : $message);
    }

    /** @throws RandomException 平台 CSPRNG 不可用时（实践中不会发生） */
    protected function createsocketID($connection): string
    {
        // 上游默认前缀固定，避免 Worker 重启后旧签名绑定到新连接。
        return random_int(1, PHP_INT_MAX) . '.' . $connection->id;
    }
}
