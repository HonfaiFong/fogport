<?php

declare(strict_types=1);

namespace app\support\Realtime;

use RuntimeException;
use stdClass;
use Webman\Push\Api;
use Webman\Push\PushException;

final class RealtimePusher
{
    /** @throws PushException webman/push HTTP 调用失败 */
    public function pushToUser(string $userId, string $type, array $data): bool
    {
        $push = config('plugin.webman.push.app');
        if (!$push || !$push['enable'] || $push['app_key'] === '' || $push['app_secret'] === '') {
            return false;
        }

        $channel = "private-user-$userId";
        $api = new Api($push['api'], $push['app_key'], $push['app_secret']);
        $info = $api->getChannelInfo($channel);
        if (!is_bool($info->occupied ?? null)) {
            throw new RuntimeException('实时推送频道状态查询失败');
        }
        if (!$info->occupied) {
            return false;
        }

        if (!$api->trigger($channel, $type, [
            'type' => $type,
            'ts' => time(),
            'data' => $data === [] ? new stdClass() : $data,
        ])) {
            throw new RuntimeException('实时推送事件发布失败');
        }

        return true;
    }

    // KICKED 由客户端按 sid 处理。强制会话鉴权由 PostgreSQL 会话表和 AuthMiddleware 执行。
    /** @throws PushException */
    public function kickSession(string $userId, string $sessionId, string $reason = 'session_revoked'): void
    {
        $this->pushToUser($userId, 'KICKED', ['sid' => $sessionId, 'reason' => $reason]);
    }

    /** @throws PushException */
    public function kickUser(string $userId, string $reason = 'account_banned'): void
    {
        $this->pushToUser($userId, 'KICKED', ['sid' => null, 'reason' => $reason]);
    }
}
