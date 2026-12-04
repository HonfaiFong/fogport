<?php

declare(strict_types=1);

namespace app\Modules\Can\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Can\Model\Can;
use app\Modules\Can\Model\Sea;
use app\Modules\Can\Presenter\CanPresenter;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use Carbon\CarbonImmutable;
use Illuminate\Redis\Connections\PhpRedisConnection;
use RedisException;
use RuntimeException;
use support\Log;
use support\Redis;
use Throwable;


/**
 * 随机捞罐候选池（Redis ZSET `fogport:sea:pool:{sea_id}`）的投影、捞取与维护。
 *
 * 一致性边界（候选从 Redis 出、权限归 PG）：
 * - 投影：只收公开罐头。分数 = created Unix 秒 + 零回复红利 14400，否则 -min(1800 × reply_count, 21600)。
 *   发帖 / 删除 / 评论计数变化在 DB::afterCommit() 后按 PG 当前状态重投影；
 *   投影失败只记日志（可观测），绝不把 PG 事务误报为失败。Redis 系统错误在捞取（读路径）直接向上抛，
 *   由全局异常处理器输出统一信封。
 * - 捞取：按分数从池顶分批取候选（每批 candidate_batch 条，最多 candidate_batches 批，
 *   常见命中只读第一批；范围随打分变化允许偏移漂移，不持久化翻页状态）→ 批内乱序取样
 *   → PG 批量复核（海 / 公开 / 非本人 / 双向拉黑；拉黑对端本次请求只查一次）→ 单次 Lua
 *   顺序 SADD 批内首个未捞 ID 到 fogport:user:seen:{user_id} 并续期 7 天（只有实际认领
 *   新项才续期）。本批被 PG 全过滤、全部已 seen、或认领后候选已不可见时，仍在总预算内
 *   推进下一批；批耗尽或池真实耗尽返回 null。Redis 脚本原子执行：同一候选并发下最多被
 *   一个请求认领。Redis 系统错误在捞取（读路径）直接向上抛，由全局异常处理器输出统一信封。
 * - 维护：Crontab 每小时修剪每海低分保留最高 keep_top，并按 updated_at 恢复近期变更；
 *   可重跑的按海分批重建入口 rebuildSea()（命令 can:rebuild-pool）。
 *
 * 本服务无状态：Redis 连接按操作现取（严禁缓存进属性），容器装配 singleton。
 * 允许继承（非 final）：仅为了故障注入测试覆写 writeTempMember 模拟重建中途失败。
 */
readonly class CanPool
{
    /** 反马太红利：零回复罐头的加分（秒） */
    public const int FRESH_BONUS = 14400;

    /** 每条回复的分数衰减（秒），封顶 6 小时 */
    public const int REPLY_DECAY = 1800;

    public const int REPLY_DECAY_CAP = 21600;

    /**
     * 原子换入 Lua 脚本（KEYS[1]=temp, KEYS[2]=live）：
     * 1. 先检查临时键类型为 zset（含缺失），不符则立即返回 NOT_SWAPPED 拒绝，不触碰任何键；
     * 2. 在 PERSIST 移除 1h TTL 之前先经 Redis 7 redis.acl_check_cmd 核对 RENAME 权限，
     *    若 RENAME 无权则提前拒绝，临时键保持原有限 TTL（即使后续 finally DEL 也失败亦不会永久残留）；
     * 3. 用 pcall 调 PERSIST；若被拒绝则以 NOT_SWAPPED 拒绝（live 未动，TTL 未动）；
     * 4. 用 pcall 调 RENAME；若在 PERSIST 之后仍因运行时错误失败，立即恢复临时键 TTL 后再返回
     *    NOT_SWAPPED 错误，避免 TTL=-1 的临时键永久残留；
     * 5. 全部成功返回 1。
     */
    public const string SWAP_SCRIPT = <<<'LUA'
local t = redis.pcall('TYPE', KEYS[1])
if type(t) ~= 'table' then
  return redis.error_reply('NOT_SWAPPED: unexpected TYPE reply')
end
if t['err'] ~= nil then
  return redis.error_reply('NOT_SWAPPED: ' .. t['err'])
end
if t['ok'] ~= 'zset' then
  return redis.error_reply('NOT_SWAPPED: rebuild temp key is not a zset')
end
if redis.acl_check_cmd and not redis.acl_check_cmd('RENAME', KEYS[1], KEYS[2]) then
  return redis.error_reply('NOT_SWAPPED: NOPERM User has no permissions to run the rename command')
end
local ttl = tonumber(redis.pcall('TTL', KEYS[1]))
local persisted = redis.pcall('PERSIST', KEYS[1])
if type(persisted) == 'table' and persisted['err'] ~= nil then
  return redis.error_reply('NOT_SWAPPED: ' .. persisted['err'])
end
local renamed = redis.pcall('RENAME', KEYS[1], KEYS[2])
if type(renamed) == 'table' and renamed['err'] ~= nil then
  redis.pcall('EXPIRE', KEYS[1], (ttl and ttl > 0) and ttl or 3600)
  return redis.error_reply('NOT_SWAPPED: ' .. renamed['err'])
end
return 1
LUA;

    public function __construct(
        private IdentityFacadeInterface $identity,
        private SafetyFacadeInterface $safety,
        private int $candidateBatch,
        private int $candidateBatches,
        private int $seenTtlSeconds,
        private int $keepTop,
        private int $restoreWindowMinutes,
    ) {
    }

    /** 捞罐池键（fogport: 前缀由连接配置补齐） */
    public static function poolKey(int $seaId): string
    {
        return "sea:pool:$seaId";
    }

    /** 已捞集合键 */
    public static function seenKey(string $userId): string
    {
        return "user:seen:$userId";
    }

    /** 池内权重：created Unix 秒 + 零回复红利 14400，否则减去 min(1800 × reply_count, 21600) */
    public static function score(Can $can): float
    {
        $created = (float) $can->created_at?->timestamp;

        return $can->reply_count === 0
            ? $created + self::FRESH_BONUS
            : $created - (float) min(self::REPLY_DECAY * $can->reply_count, self::REPLY_DECAY_CAP);
    }

    /**
     * 按罐头 ID 从 PG 重读当前状态并投影（afterCommit 后调用，PG 是唯一权威）：
     * 公开 → ZADD 当前分数；其他状态 → ZREM。
     * 任何 Redis 故障只记 warning，不向上传播（PG 主流程已完成）。
     */
    public function projectById(string $canId): void
    {
        try {
            $can = Can::query()->whereKey($canId)->first();
            if ($can === null) {
                return;
            }
            self::project($can);
        } catch (Throwable $e) {
            $this->logProjectionFailure($canId, $e);
        }
    }

    /**
     * 投影一个已加载的罐头（公开入池，其余移除）；异常向上传播给调用方的统一兜底
     *
     * @throws Throwable Redis 故障（所有调用方均有 catch / afterCommit 兜底）
     */
    public static function project(Can $can): void
    {
        $redis = Redis::connection();
        $key = self::poolKey($can->sea_id);
        if ($can->visibility !== Can::VISIBILITY_PUBLIC) {
            // zRem 返回移除条数（0=本来不在池），false 才是命令级错误
            if ($redis->command('zRem', [$key, $can->id]) === false) {
                throw new RuntimeException('捞罐池投影失败（Redis 命令错误）');
            }

            return;
        }
        // zAdd 返回新增/更新条数（0/1 都是成功），false 才是命令级错误
        if ($redis->command('zAdd', [$key, self::score($can), $can->id]) === false) {
            throw new RuntimeException('捞罐池投影失败（Redis 命令错误）');
        }
    }

    /**
     * 随机捞罐：返回一罐公开、非本人、未拉黑、未捞过的罐头视图；候选耗尽返回 null。
     *
     * 按分数从池顶分批推进：固定批次窗口——第 $b 批固定读取
     * [b × candidate_batch, (b+1) × candidate_batch - 1]，最多 candidate_batches 批
     * （默认 3×200=600），两个预算（批数与扫描位置）都被循环结构硬性约束，短批返回
     * 或池中途增长都不会放大读取范围；常见命中只读第一批。范围随打分变化允许偏移漂移，
     * 不持久化翻页状态，也不扩大权限承诺（每批仍全量 PG 复核）。
     *
     * Redis 错误语义（显式区分，绝不把错误误报为「捞空」）：
     * - zRevRange 返回 false（如 WRONGTYPE 等命令级错误）→ 抛 RuntimeException（全局
     *   异常处理器统一信封）；空数组才是真实的池耗尽；
     * - Lua 认领脚本返回空串（''）表示「本批全部已捞过」（显式耗尽值）；false 表示
     *   脚本级错误 → 抛 RuntimeException。
     * Redis 系统错误向上抛出，消息不含服务地址 / 凭据 / 业务原文。
     *
     * @return array|null CanPresenter 白名单视图
     *
     * @throws BusinessException 海不存在 404
     * @throws RuntimeException Redis 命令或脚本级错误
     */
    public function pick(string $viewerId, int $seaId): ?array
    {
        if (!Sea::query()->whereKey($seaId)->exists()) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '情绪海不存在', 404);
        }

        $redis = Redis::connection();
        $seenKey = self::seenKey($viewerId);
        // 拉黑对端本次请求只查询一次（involving 并集读），每批 PG 复核复用同一集合
        $blockedPeers = $this->safety->getMutuallyBlockedUserIds($viewerId);
        $batches = max(1, $this->candidateBatches);

        for ($batch = 0; $batch < $batches; $batch++) {
            $offset = $batch * $this->candidateBatch;
            $ids = $redis->command('zRevRange', [self::poolKey($seaId), $offset, $offset + $this->candidateBatch - 1]);
            // false 是 phpredis 的命令级错误信号（空池返回空数组）；误当空结果会把故障报成 200 {item:null}
            if ($ids === false) {
                throw new RuntimeException('捞罐候选读取失败（Redis 命令错误）');
            }
            $ids = is_array($ids) ? array_values(array_map('strval', $ids)) : [];
            if ($ids === []) {
                return null; // 池真实耗尽（本批窗口起点已无候选）
            }
            $poolEndedHere = count($ids) < $this->candidateBatch; // 池尾落在窗口内：后面不再有候选
            shuffle($ids);

            // PG 批量复核本批：候选从 Redis 出，权限一律 PG（海 / 公开 / 非本人 / 双向拉黑）
            $query = Can::query()->scopes(['inSea' => [$seaId]])
                ->whereIn('id', $ids)
                ->where('visibility', Can::VISIBILITY_PUBLIC)
                ->where('author_user_id', '!=', $viewerId);
            if ($blockedPeers !== []) {
                $query->whereNotIn('author_user_id', $blockedPeers);
            }
            $allowed = $query->get(['id'])->keyBy('id');

            $candidates = array_values(array_filter(
                $ids,
                static fn (string $id): bool => $allowed->has($id),
            ));
            if ($candidates === []) {
                // 本批全被 PG 过滤：若池尾已在本窗口内则确认耗尽，否则推进下一批
                if ($poolEndedHere) {
                    return null;
                }
                continue;
            }

            // 批内剩余候选循环认领：单次 Lua 顺序 SADD 批内首个未捞 ID 并续期 7 天；
            // 认领后重读 PG 实况（海 / 公开 / 非本人）并复核该作者双向拉黑；
            // 若该候选已失效或命中拉黑竞态，保留 seen 认领语义、不因单用户拉黑删除公共候选，
            // 并继续尝试该批剩余候选，全部失败后再按池尾或批次预算（最多 3×200）推进。
            $remaining = $candidates;
            while ($remaining !== []) {
                $claimed = $this->claimCandidates($redis, $seenKey, $remaining);
                if ($claimed === '') {
                    break; // 本批剩余合法候选均已被本用户捞过
                }

                $can = Can::query()->whereKey($claimed)->first();
                if ($can !== null
                    && $can->sea_id === $seaId
                    && $can->visibility === Can::VISIBILITY_PUBLIC
                    && $can->author_user_id !== $viewerId
                    && !$this->safety->isMutuallyBlocked($viewerId, $can->author_user_id)) {
                    return CanPresenter::renderMany([$can], $this->identity, $viewerId)[0];
                }

                $nextRemaining = array_values(array_filter(
                    $remaining,
                    static fn (string $id): bool => $id !== $claimed,
                ));
                if (count($nextRemaining) === count($remaining)) {
                    break;
                }
                $remaining = $nextRemaining;
            }

            if ($poolEndedHere) {
                return null;
            }
        }

        return null; // 批数预算耗尽（默认 3 批 / 600 个窗口位置）：本次请求按候选耗尽处理
    }

    /**
     * 批内候选的原子认领（protected 供测试观察）。
     *
     * @param list<string> $candidates 批内通过 PG 复核的候选（乱序）
     * @return string 已认领的候选 ID；'' 表示本批全部已捞过（显式耗尽值）
     * @throws RuntimeException 脚本级错误（统一失败，消息不含地址 / 凭据 / 业务原文）
     */
    protected function claimCandidates($redis, string $seenKey, array $candidates): string
    {
        try {
            $claimed = $redis->command('eval', [
                "local ttl = tonumber(table.remove(ARGV, 1))\n"
                . "for _, id in ipairs(ARGV) do\n"
                . "  if redis.call('SADD', KEYS[1], id) == 1 then\n"
                . "    redis.call('EXPIRE', KEYS[1], ttl)\n"
                . "    return id\n"
                . "  end\n"
                . "end\n"
                . "return ''",
                [$seenKey, $this->seenTtlSeconds, ...$candidates],
                1,
            ]);
        } catch (Throwable $e) {
            throw new RuntimeException('捞罐候选认领失败（Redis 脚本错误）', 0, $e);
        }
        if ($claimed === false || $claimed === null) {
            throw new RuntimeException('捞罐候选认领失败（Redis 脚本错误）');
        }

        return (string) $claimed;
    }

    /**
     * Crontab 小时维护：逐海先按 updated_at 恢复近期变更投影（公开 → ZADD 当前分，非公开 → ZREM 清残留），
     * 再修剪低分保留最高 keep_top；按海隔离失败，单海失败只记该海 ID / 阶段 / 脱敏异常类别，不阻断其他海。
     *
     * @return int 本次恢复投影的罐头数
     */
    public function pruneAndRestore(): int
    {
        return $this->pruneAndRestoreWithSummary()['restored'];
    }

    /**
     * 逐海先恢复再修剪并返回结构化汇总（供 Crontab 区分成功 / 部分失败 / 失败）。
     *
     * @return array{
     *     status: 'success'|'partial_failure'|'failed',
     *     total_seas: int,
     *     succeeded: int,
     *     failed: int,
     *     restored: int,
     *     failures: list<array{sea_id: int|null, stage: string, exception: class-string}>
     * }
     */
    public function pruneAndRestoreWithSummary(): array
    {
        $restored = 0;
        $succeeded = 0;
        $failures = [];

        try {
            $redis = Redis::connection();
            $since = CarbonImmutable::now('UTC')->subMinutes($this->restoreWindowMinutes);
            $seaIds = Sea::query()->orderBy('id')->pluck('id')->all();
        } catch (Throwable $e) {
            $failure = ['sea_id' => null, 'stage' => 'prepare', 'exception' => $e::class];
            Log::warning('can pool sea maintenance failed', $failure);

            return [
                'status' => 'failed',
                'total_seas' => 0,
                'succeeded' => 0,
                'failed' => 1,
                'restored' => 0,
                'failures' => [$failure],
            ];
        }

        foreach ($seaIds as $rawSeaId) {
            $seaId = (int) $rawSeaId;
            $stage = 'restore';
            try {
                $restored += $this->resyncRecent($seaId, $since);
                $stage = 'prune';
                // 返回移除条数（0=无可修剪），false 是命令级错误：仅标记本海失败（下海继续、下周期自愈）
                if ($redis->command('zRemRangeByRank', [self::poolKey($seaId), 0, -($this->keepTop + 1)]) === false) {
                    throw new RuntimeException('捞罐池修剪失败（Redis 命令错误）');
                }
                $succeeded++;
            } catch (Throwable $e) {
                $failure = [
                    'sea_id' => $seaId,
                    'stage' => $stage,
                    'exception' => $e::class,
                ];
                $failures[] = $failure;
                Log::warning('can pool sea maintenance failed', $failure);
            }
        }

        $failed = count($failures);
        $status = match (true) {
            $failed === 0 => 'success',
            $succeeded > 0 => 'partial_failure',
            default => 'failed',
        };

        return [
            'status' => $status,
            'total_seas' => count($seaIds),
            'succeeded' => $succeeded,
            'failed' => $failed,
            'restored' => $restored,
            'failures' => $failures,
        ];
    }

    /**
     * 可重跑的按海分批重建（幂等）：分批累积到独立临时键（批间修剪，构建期即受容量约束，
     * 不全量历史驻留）→ 临时键修剪容量上限 → **单次 Lua 原子换入**（脚本内先校验临时键
     * 类型，并在 PERSIST 移除 1h TTL 前先用 Redis 7 acl_check_cmd 核对 RENAME 权限，随后
     * pcall 执行 PERSIST 与 RENAME；若 RENAME 仍失败则脚本内恢复临时键 TTL 后再返回
     * NOT_SWAPPED 错误）→ 空海清掉 live 并按重建起点 resync 收敛 → 换入后 resync 近期变更
     * 收敛并发写 → 收敛后再次修剪。
     *
     * 异常与告警语义（三类结果，代码 / CLI / 04-can 一致）：
     * - **已知换入前失败**（扫描、临时键写入/修剪、空海 DEL 被服务端明确拒收、换入前被服务端
     *   明确拒绝 NOT_SWAPPED / NOPERM 等）：live 键未被触碰，旧池保留原样，抛 RuntimeException
     *   （CLI 报「旧池保留，可重跑」）；临时键由 finally 清理 + 保留 TTL 双保险。
     * - **换入结果未确认**（向 Redis 发出换入或空海 DEL 命令后未收到明确执行结果，如网络断开 /
     *   读超时 / 无服务端前置拒收证据的 false 或异常）：抛 PoolSwapUncertainException（「换入结果未确认」，
     *   CLI 同样报「换入结果未确认」，不保证旧池状态，可重跑）。
     * - **已换入后修复失败**（resync / 收敛后修剪含 zRemRangeByRank 返回 false）：池已切换为新池，
     *   异常只记 warning（不向上抛、不回报「旧池保留」，且不承诺池大小在容量上限内），
     *   由每小时定时恢复（pruneAndRestore）收敛，且重建本身可重跑。
     *
     * TTL 语义：Redis RENAME 会把临时键的 1 小时 TTL 带到 live 键——换入必须与 PERSIST 同一 Lua
     * 原子完成，否则整池一小时后无故丢失；RENAME 被拒或失败时，提前校验 + 脚本内恢复保证临时键
     * 不因失去 TTL 而永久残留。空海清掉 live 不残留旧池，重建期间的并发发布由 resync 补回。
     * 排序为重建时刻快照（近似最新），最终一致由换入后 resync 收敛。
     * 供 `php webman can:rebuild-pool` 与故障恢复使用。
     *
     * @param int $chunk 每批罐头数（1~5000）
     *
     * @return int 累积进临时键的公开罐头数（正常收敛受 keep_top 容量约束；换入后修剪失败时可能超限，待定时恢复收敛）
     *
     * @throws PoolSwapUncertainException 服务端未确认换入结果（不保证旧池状态）
     * @throws Throwable 已确认换入前失败（旧池保留）；已换入后的修复失败只记 warning 不上抛
     */
    public function rebuildSea(int $seaId, int $chunk = 500): int
    {
        $chunk = max(1, min($chunk, 5000));
        $redis = Redis::connection();
        $live = self::poolKey($seaId);
        $startedAt = CarbonImmutable::now('UTC');
        $temp = $live . ':rebuild:' . bin2hex(random_bytes(6));
        $count = 0;

        try {
            Can::query()->scopes(['inSea' => [$seaId]])->where('visibility', Can::VISIBILITY_PUBLIC)
                ->orderBy('id')->chunkById($chunk, function ($cans) use ($redis, $temp, &$count): void {
                    foreach ($cans as $can) {
                        $this->writeTempMember($temp, $can);
                        $count++;
                    }
                    // 构建期按批修剪：临时池不全量历史驻留，峰值受 keep_top + 批大小约束
                    if ($redis->command('zRemRangeByRank', [$temp, 0, -($this->keepTop + 1)]) === false) {
                        throw new RuntimeException('捞罐池重建批间修剪失败（Redis 命令错误，旧池保留，可重跑）');
                    }
                });

            if ($count === 0) {
                // 空海：清掉 live 不残留旧池（整数 0 与正整数均确认成功）；
                // 仅在收到服务端明确前置拒收时确认「旧池保留」，未获确证的 false / 传输异常一律报结果未确认。
                $preSwapMsg = '捞罐池重建空海清理失败（旧池保留，可重跑）';
                $uncertainMsg = '捞罐池重建换入结果未确认（空海清理未收到服务端确认，不保证旧池状态，可重跑）';
                $this->clearLastRedisError($redis);
                try {
                    $deleted = $redis->command('del', [$live]);
                } catch (Throwable $e) {
                    $this->throwSwapFailure($redis, null, $e, $preSwapMsg, $uncertainMsg);
                }
                if (!is_int($deleted)) {
                    $this->throwSwapFailure($redis, $deleted, null, $preSwapMsg, $uncertainMsg);
                }

                try {
                    $this->resyncRecent($seaId, $startedAt);
                } catch (Throwable $e) {
                    Log::warning('can pool rebuild resync failed', ['sea_id' => $seaId, 'exception' => $e::class]);
                }

                return 0;
            }

            // 临时键容量上限（批间已增量修剪，这里兜底收尾）
            if ($redis->command('zRemRangeByRank', [$temp, 0, -($this->keepTop + 1)]) === false) {
                throw new RuntimeException('捞罐池重建收尾修剪失败（Redis 命令错误，旧池保留，可重跑）');
            }
            // 原子换入：只有脚本显式返回 1 才确认换入成功；
            // 仅当收到 Redis 服务端明确的换入前拒收（NOT_SWAPPED: / NOPERM / READONLY 等）时
            // 才可确认「旧池保留」，网络断开 / 超时 / 无服务端前置错误的 false 一律按结果未确认处理。
            $swapPreSwapMsg = '捞罐池重建换入失败（旧池保留，可重跑）';
            $swapUncertainMsg = '捞罐池重建换入结果未确认（服务端未返回确认，不保证旧池状态，可重跑）';
            $this->clearLastRedisError($redis);
            try {
                $swapped = $redis->command('eval', [
                    self::SWAP_SCRIPT,
                    [$temp, $live],
                    2,
                ]);
            } catch (Throwable $e) {
                $this->throwSwapFailure($redis, null, $e, $swapPreSwapMsg, $swapUncertainMsg);
            }
            if ($swapped !== 1) {
                $this->throwSwapFailure($redis, $swapped, null, $swapPreSwapMsg, $swapUncertainMsg);
            }
        } finally {
            // 换入前失败 / 中断路径清理临时键（成功时 rename 已移走临时键，del 为无害空操作）
            try {
                $redis->command('del', [$temp]);
            } catch (Throwable) {
                // 未换入路径下临时键仍保留有限 TTL 兜底
            }
        }

        // ---- 换入已完成：以下为「换入后修复段」，失败只记 warning（已切换，可重跑 / 定时恢复收敛） ----
        try {
            $this->resyncRecent($seaId, $startedAt);
            // resync 可能再超 cap：收敛后再次修剪（与 pruneAndRestore 的「恢复后修剪」同序）
            if ($redis->command('zRemRangeByRank', [$live, 0, -($this->keepTop + 1)]) === false) {
                throw new RuntimeException('捞罐池重建后修剪失败（Redis 命令错误）');
            }
        } catch (Throwable $e) {
            Log::warning('can pool rebuild resync failed', ['sea_id' => $seaId, 'exception' => $e::class]);
        }

        return $count;
    }

    /**
     * 临时键写入（protected 供故障注入测试覆写）：写入即续 TTL，异常中断的临时键 1 小时内自动消亡
     *
     * @throws Throwable Redis 故障向上传播（换入前失败，旧池保留）
     */
    protected function writeTempMember(string $temp, Can $can): void
    {
        $redis = Redis::connection();
        // false 是命令级错误（zAdd 正常返回 0/1）；静默吞掉会让损坏的临时池在换入后被误报为成功
        if ($redis->command('zAdd', [$temp, self::score($can), $can->id]) === false) {
            throw new RuntimeException('捞罐池重建临时键写入失败（Redis 命令错误，旧池保留，可重跑）');
        }
        if ($redis->command('expire', [$temp, 3600]) === false) {
            throw new RuntimeException('捞罐池重建临时键续期失败（Redis 命令错误，旧池保留，可重跑）');
        }
    }

    /** 按窗口 resync 单海近期变更投影（公开 → ZADD 当前分，非公开 → ZREM 清残留），返回投影条数（protected 供空海收敛测试覆写） */
    protected function resyncRecent(int $seaId, CarbonImmutable $since): int
    {
        $restored = 0;
        Can::query()->scopes(['inSea' => [$seaId]])->where('updated_at', '>=', $since->format('Y-m-d H:i:sP'))
            ->orderBy('id')->chunkById(500, function ($cans) use (&$restored): void {
                foreach ($cans as $can) {
                    self::project($can);
                    $restored++;
                }
            });

        return $restored;
    }

    /**
     * 仅判定空海 DEL / Lua 换入失败时的服务端拒收证据：
     * 只有捕获到明确 Redis 前置拒收异常或 lastError 命中拒收前缀时，方可确认「旧池保留」；
     * 其余异常（如读超时/断连）或无服务端前置拒收证据的 false / 非预期返回值，一律抛 PoolSwapUncertainException。
     */
    private function throwSwapFailure(
        object $redis,
        mixed $result,
        ?Throwable $error,
        string $preSwapMessage,
        string $uncertainMessage,
    ): never {
        if ($error !== null) {
            if ($error instanceof RedisException && $this->isConfirmedPreSwapFailure($error->getMessage())) {
                throw new RuntimeException($preSwapMessage, 0, $error);
            }

            throw new PoolSwapUncertainException($uncertainMessage, 0, $error);
        }

        $lastError = $this->lastRedisError($redis);
        if ($result === false && $lastError !== null && $this->isConfirmedPreSwapFailure($lastError)) {
            throw new RuntimeException($preSwapMessage);
        }

        throw new PoolSwapUncertainException($uncertainMessage);
    }

    private function isConfirmedPreSwapFailure(string $message): bool
    {
        if (str_starts_with($message, 'NOT_SWAPPED:')) {
            return true;
        }

        foreach ([
            'NOPERM ',
            'READONLY ',
            'LOADING ',
            'MISCONF ',
            'BUSY ',
            'OOM ',
            'NOSCRIPT ',
            'CROSSSLOT ',
            'WRONGTYPE ',
            'ERR ACL failure',
        ] as $prefix) {
            if (str_starts_with($message, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function clearLastRedisError(object $redis): void
    {
        if ($redis instanceof PhpRedisConnection) {
            $client = $redis->client();
            if (is_object($client) && method_exists($client, 'clearLastError')) {
                $client->clearLastError();
            }
        }
    }

    private function lastRedisError(object $redis): ?string
    {
        if ($redis instanceof PhpRedisConnection) {
            $client = $redis->client();
            if (is_object($client) && method_exists($client, 'getLastError')) {
                $error = $client->getLastError();

                return is_string($error) && $error !== '' ? $error : null;
            }
        }

        return null;
    }

    private function logProjectionFailure(string $canId, Throwable $e): void
    {
        try {
            // 只记异常类别与目标 ID：不落连接异常原文（可能含 DSN / 主机等敏感环境信息）
            Log::warning('can pool projection failed', ['can_id' => $canId, 'exception' => $e::class]);
        } catch (Throwable) {
            error_log('can pool projection failed');
        }
    }
}
