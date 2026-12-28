<?php

declare(strict_types=1);

namespace app\support\Realtime;

use Carbon\CarbonImmutable;
use Ramsey\Uuid\Uuid;
use support\Redis;

final class Presence
{
    public static function authorize(string $user, string $sid, string $socket): void
    {
        Redis::setex("ws:auth:$user:$socket", 60, $sid);
    }

    public static function subscribe(string $channel, string $socket): void
    {
        $user = substr($channel, strlen('private-user-'));
        if (!Uuid::isValid($user)) {
            return;
        }
        $sid = Redis::get("ws:auth:$user:$socket");
        if ($sid && !Redis::exists("ws:left:$user:$socket")) {
            Redis::setex("ws:online:$user:$socket", 60, $sid);
            self::touch($user, $socket);
        }
    }

    public static function heartbeat(string $channel, string $socket, bool $leave = false): void
    {
        $user = substr($channel, strlen('private-user-'));
        if (!Uuid::isValid($user)) {
            return;
        }
        if ($leave) {
            if (!Redis::exists("ws:left:$user:$socket")) {
                $last = Redis::get("ws:last:$user:$socket");
                $time = $last && microtime(true) - (float) $last >= 60 ? $last : microtime(true);
                Redis::setex("ws:left:$user:$socket", 420, (string) $time);
            }
            Redis::del("ws:online:$user:$socket");
            Redis::zrem("ws:sockets:$user", $socket);
        } elseif (Redis::expire("ws:online:$user:$socket", 60)) {
            self::touch($user, $socket);
        }
    }

    private static function touch(string $user, string $socket): void
    {
        Redis::setex("ws:last:$user:$socket", 420, (string) microtime(true));
        Redis::zadd("ws:sockets:$user", time() + 60, $socket);
        Redis::expire("ws:sockets:$user", 65);
    }

    /** 连接关闭用实际关闭时间，进程意外退出时以最后一次可信心跳为准。 */
    public static function disconnectedAt(string $user, string $sid, string $socket): ?CarbonImmutable
    {
        $left = Redis::get("ws:left:$user:$socket");
        if (!$left && self::online($user, $sid, $socket)) {
            return null;
        }
        $time = $left ?: Redis::get("ws:last:$user:$socket");

        return CarbonImmutable::createFromTimestampUTC($time ?: 0);
    }

    public static function sessions(string $user): array
    {
        Redis::zremrangebyscore("ws:sockets:$user", '-inf', time());

        $sockets = Redis::zrange("ws:sockets:$user", 0, -1);
        if (!$sockets) {
            return [];
        }
        $keys = array_map(static fn ($socket) => "ws:online:$user:$socket", $sockets);

        return array_values(array_unique(array_filter(Redis::mget($keys))));
    }

    public static function online(string $user, string $sid, string $socket): bool
    {
        return Redis::get("ws:online:$user:$socket") === $sid;
    }
}
