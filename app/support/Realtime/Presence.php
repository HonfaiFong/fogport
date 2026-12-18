<?php

declare(strict_types=1);

namespace app\support\Realtime;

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
        if (!\Ramsey\Uuid\Uuid::isValid($user)) {
            return;
        }
        $sid = Redis::get("ws:auth:$user:$socket");
        if ($sid) {
            Redis::setex("ws:online:$user:$socket", 25, $sid);
            self::touch($user, $socket);
        }
    }

    public static function heartbeat(string $channel, string $socket, bool $leave = false): void
    {
        $user = substr($channel, strlen('private-user-'));
        if (!\Ramsey\Uuid\Uuid::isValid($user)) {
            return;
        }
        if ($leave) {
            Redis::del("ws:online:$user:$socket");
            Redis::zrem("ws:sockets:$user", $socket);
        } elseif (Redis::expire("ws:online:$user:$socket", 25)) {
            self::touch($user, $socket);
        }
    }

    private static function touch(string $user, string $socket): void
    {
        Redis::zadd("ws:sockets:$user", time() + 25, $socket);
        Redis::expire("ws:sockets:$user", 30);
    }

    public static function any(string $user): bool
    {
        Redis::zremrangebyscore("ws:sockets:$user", '-inf', time());

        return Redis::zcard("ws:sockets:$user") > 0;
    }

    public static function online(string $user, string $sid, string $socket): bool
    {
        return Redis::get("ws:online:$user:$socket") === $sid;
    }
}
