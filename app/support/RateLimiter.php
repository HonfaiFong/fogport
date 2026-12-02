<?php

namespace app\support;

use Illuminate\Redis\Connections\Connection;

/**
 * 固定窗口限流（Redis 原子计数）。
 *
 * 键格式 rl:{scene}:{key}，由 config/redis.php 的 fogport: 前缀补齐为
 * PROJECT_SPEC.md 第 6 节约定的 fogport:rl:{scene}:{key}。本类无状态，可跨请求复用。
 */
final class RateLimiter
{
    private const string HIT_LUA = <<<'LUA'
        local current = redis.call('INCR', KEYS[1])
        if current == 1 then
            redis.call('EXPIRE', KEYS[1], ARGV[1])
        end
        return current
        LUA;

    public function __construct(private readonly Connection $redis)
    {
    }

    /**
     * 记一次命中；窗口内累计超过 limit 时返回 false。
     *
     * @param string $scene 场景，如 auth:challenge
     * @param string $key 维度，如 ip:{ip} 或 user:{userId}
     */
    public function allow(string $scene, string $key, int $limit, int $windowSeconds): bool
    {
        // 不要手动拼前缀：phpredis 会把 OPT_PREFIX 自动套到 EVAL 的 KEYS 上（手动拼会变成 fogport:fogport:...）
        /** @noinspection PhpPossiblePolymorphicInvocationInspection Webman 配置使用 PhpRedis，连接支持 eval。 */
        $current = $this->redis->eval(self::HIT_LUA, 1, "rl:$scene:$key", $windowSeconds);

        return (int) $current <= $limit;
    }
}
