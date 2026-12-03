<?php

declare(strict_types=1);

namespace app\support\Realtime;

use RuntimeException;
use stdClass;
use Webman\Push\Api;
use Webman\Push\PushException;

/**
 * 私有频道实时推送封装（单机 webman/push v1.1.1 回环 API）。
 *
 * 不做发送前在线查询：锁定的 webman/push v1.1.1 对无订阅者频道同样返回发布成功
 * （vendor Server::onApiClientMessage 的 events 分支无条件 publishToClients 后回 `{}`），
 * 频道占用查询只是一次额外的回环 HTTP 往返，且结果在发布瞬间即可能过期——
 * 离线判定由调用方按业务语义处理（普通提醒只发空载荷，客户端收到帧后走 HTTP
 * after_seq 补齐；离线 Push 是独立链路）。
 *
 * 返回值语义：true = 发布被回环 API 接受（不承诺在线送达）；false = WS 禁用 / 凭据未配置
 * （调用方静默转投既有链路）；查询或发布失败抛异常（真实失败不由本类吞掉）。
 */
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
