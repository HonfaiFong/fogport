<?php

namespace app\support;

use Illuminate\Redis\Connections\Connection;
use Random\RandomException;
use RuntimeException;

/**
 * 精确滑动窗口限流（Redis ZSET + Lua 原子脚本）。
 *
 * 键格式 rl:sliding:{scene}:{key}（ZSET：member 为本次请求的随机标识，score 为 Redis TIME 的
 * Unix 毫秒），由 config/redis.php 的 fogport: 前缀补齐为 PROJECT_SPEC.md 第 6 节约定的
 * fogport:rl:sliding:{scene}:{key}。旧固定窗口 String 键 fogport:rl:{scene}:{key} 不再读写，
 * 随自身 TTL 自然过期，统一切流后首个窗口重新计数。本类无状态，可跨请求复用。
 */
final class RateLimiter
{
    /**
     * 单键原子滑动窗口：剪掉窗外记录后计数未满才 NX 写入并续期。返回 1=放行，0=拒绝。
     *
     * score 与剪除阈值都取自同一次 TIME，同毫秒的多条记录（member 不同）各自占一个名额；
     * 拒绝不新增不续期（会清理窗外旧记录）。
     */
    private const string SLIDING_LUA = <<<'LUA'
        local time = redis.call('TIME')
        local nowMs = time[1] * 1000 + math.floor(time[2] / 1000)
        local windowMs = tonumber(ARGV[1])
        redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', nowMs - windowMs)
        if redis.call('ZCARD', KEYS[1]) >= tonumber(ARGV[2]) then
            return 0
        end
        if redis.call('ZADD', KEYS[1], 'NX', nowMs, ARGV[3]) == 0 then
            return 0
        end
        redis.call('PEXPIRE', KEYS[1], ARGV[1])
        return 1
        LUA;

    public function __construct(private readonly Connection $redis)
    {
    }

    /**
     * 记一次命中；滑动窗口内的记录数达到 limit 时拒绝（拒绝不新增记录、不续期 TTL）。
     *
     * @param string $scene 场景，如 auth:challenge
     * @param string $key 维度，如 ip:{ip} 或 user:{userId}
     * @throws RandomException 无法生成窗口成员 ID
     */
    public function allow(string $scene, string $key, int $limit, int $windowSeconds): bool
    {
        // 不要手动拼前缀：phpredis 会把 OPT_PREFIX 自动套到 EVAL 的 KEYS 上（手动拼会变成 fogport:fogport:...）
        /** @noinspection PhpPossiblePolymorphicInvocationInspection Webman 配置使用 PhpRedis，连接支持 eval。 */
        $allowed = $this->redis->eval(
            self::SLIDING_LUA,
            1,
            "rl:sliding:$scene:$key",
            $windowSeconds * 1000,
            $limit,
            bin2hex(random_bytes(16)),
        );

        if ($allowed === 1) {
            return true;
        }
        if ($allowed === 0) {
            return false;
        }

        // false（连接失败等）或其他意外返回一律抛错走全局异常链路：既不误放行，也不把 Redis 故障冒充 429
        throw new RuntimeException('限流脚本返回意外值：' . get_debug_type($allowed));
    }
}
