<?php

declare(strict_types=1);

namespace app\Modules\Safety\Service;

use app\Modules\Safety\Model\UserBlock;
use Illuminate\Redis\Connections\Connection;

/**
 * 双向拉黑关系缓存（Redis Set）。
 *
 * 键 block:rel:{user_id}（fogport: 前缀由连接配置补齐），成员是与该用户存在任意方向
 * 拉黑关系的对端 UUID（双向并集），TTL 取 safety.block_cache_ttl。空关系写哨兵成员
 * __EMPTY__ 防缓存穿透，读取时过滤；键不存在（过期 / 失效）才回源 PostgreSQL 并回填。
 *
 * UUID 归一化：PostgreSQL 的 UUID 比较不区分大小写，但 Redis 键与集合成员比较区分，
 * 入参与回源结果一律 strtolower，防止大写形式访问分裂缓存键或绕过判定。
 *
 * 一致性由写入方的失效协议保证：拉黑 / 解除 / 注销清理都在 DB::afterCommit() 中
 * 同时失效双端缓存。本类持有 Redis 连接，容器装配必须用 bind（每请求现取连接）。
 */
final class BlockCache
{
    /** 空关系哨兵成员：防止「查无数据 → 不建缓存 → 每次回源」 */
    public const string EMPTY_SENTINEL = '__EMPTY__';

    private const string KEY_TEMPLATE = 'block:rel:%s';

    public function __construct(private readonly Connection $redis, private readonly int $ttl)
    {
    }

    /**
     * 用户的全量双向拉黑关联（对端 UUID 列表，小写）。热路径 1 次 RTT：
     * sMembers 非空（含哨兵）直接过滤返回；为空（键不存在或刚过期）才回源 PG 并回填。
     *
     * @return list<string>
     */
    public function getBlockedIds(string $userId): array
    {
        $key = self::key($userId);

        /** @var list<string> $members */
        $members = $this->redis->command('sMembers', [$key]);
        if ($members !== []) {
            return array_values(array_filter($members, static fn (string $member): bool => $member !== self::EMPTY_SENTINEL));
        }

        return $this->refresh(strtolower($userId), $key);
    }

    /** 双向拉黑判定：b ∈ rel(a)（rel 本身是双向并集，查单侧即可） */
    public function isMutuallyBlocked(string $userA, string $userB): bool
    {
        $userA = strtolower($userA);
        $userB = strtolower($userB);
        if ($userA === $userB) {
            return false;
        }

        return in_array($userB, $this->getBlockedIds($userA), true);
    }

    /** 失效一批用户的缓存键（写入方在 DB::afterCommit() 中调用） */
    public function invalidate(string ...$userIds): void
    {
        if ($userIds === []) {
            return;
        }
        $keys = array_map(static fn (string $userId): string => self::key($userId), array_unique($userIds));
        $this->redis->command('del', $keys);
    }

    /** 回源 PostgreSQL 并回填；直接返回回源结果（小写），省去回填后的第二次 sMembers @return list<string> */
    private function refresh(string $userId, string $key): array
    {
        $peers = UserBlock::query()->involving($userId)->get(['blocker_user_id', 'blocked_user_id'])
            ->map(static fn (UserBlock $block): array => [$block->blocker_user_id, $block->blocked_user_id])
            ->flatten()
            ->map(static fn (string $peer): string => strtolower($peer))
            ->unique()
            ->reject(static fn (string $peer): bool => $peer === $userId)
            ->values();

        if ($peers->isEmpty()) {
            $this->redis->command('sAdd', [$key, self::EMPTY_SENTINEL]);
        } else {
            $this->redis->command('sAdd', [$key, ...$peers->all()]);
        }
        $this->redis->command('expire', [$key, $this->ttl]);

        return $peers->all();
    }

    /** 缓存键：UUID 一律小写，保证大写形式访问命中同一个键 */
    private static function key(string $userId): string
    {
        return sprintf(self::KEY_TEMPLATE, strtolower($userId));
    }
}
