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

            // 单次 Lua 顺序 SADD 批内首个未捞 ID：Redis 脚本原子执行，并发下同一候选最多被一个请求认领；
            // 只有实际认领新项才续期 seen Set。返回 ''（显式耗尽值）= 本批全部已捞过。
            // 脚本级错误统一失败：phpredis 对 EVAL 错误抛 RedisException（如 WRONGTYPE、
            // NOPERM），部分驱动返回 false——两者都不允许被误读为「本批已捞过」
            $claimed = $this->claimCandidates($redis, $seenKey, $candidates);
            if ($claimed === '' || $claimed === null) {
                if ($poolEndedHere) {
                    return null;
                }
                continue; // 本批全部已捞过：推进下一批
            }

            $can = Can::query()->whereKey((string) $claimed)->first();
            if ($can === null || $can->visibility !== Can::VISIBILITY_PUBLIC) {
                // 认领后候选已不可见（Redis 投影滞后）：若池尾已在本窗口内则确认耗尽，
                // 否则推进下一批；afterCommit 投影会修正滞后
                if ($poolEndedHere) {
                    return null;
                }
                continue;
            }

            return CanPresenter::renderMany([$can], $this->identity, $viewerId)[0];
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
     * Crontab 小时维护：先按 updated_at 恢复近期变更投影（公开 → ZADD 当前分，非公开 → ZREM 清残留），
     * 再每海修剪低分保留最高 keep_top——顺序必须是「恢复后修剪」，否则恢复会把池顶回容量上限之上。
     * 任何失败只记日志（异常类别，不落连接异常原文；下个周期自愈），不向上传播打断 Crontab 进程。
     *
     * @return int 本次恢复投影的罐头数
     */
    public function pruneAndRestore(): int
    {
        $restored = 0;
        try {
            $redis = Redis::connection();
            $since = CarbonImmutable::now('UTC')->subMinutes($this->restoreWindowMinutes);
            $seaIds = Sea::query()->orderBy('id')->pluck('id');

            foreach ($seaIds as $seaId) {
                $restored += $this->resyncRecent((int) $seaId, $since);
            }

            // 恢复之后统一修剪：按分数升序移除头部，保留最高 keep_top 条
            foreach ($seaIds as $seaId) {
                // 返回移除条数（0=无可修剪），false 是命令级错误：作为本周期维护失败记 warning（下周期自愈）
                if ($redis->command('zRemRangeByRank', [self::poolKey((int) $seaId), 0, -($this->keepTop + 1)]) === false) {
                    throw new RuntimeException('捞罐池修剪失败（Redis 命令错误）');
                }
            }
        } catch (Throwable $e) {
            Log::warning('can pool prune/restore failed', ['exception' => $e::class]);
        }

        return $restored;
    }

    /**
     * 可重跑的按海分批重建（幂等）：分批累积到独立临时键（批间修剪，构建期即受容量约束，
     * 不全量历史驻留）→ 临时键修剪容量上限 → **单次 Lua 原子换入**（脚本内先校验临时键
     * 类型，再 PERSIST 去掉临时 TTL，最后 RENAME 换入——失败必然发生在 RENAME 之前，
     * live 键未被触碰）→ 空海同样按重建起点 resync 收敛 → 换入后 resync 近期变更收敛
     * 并发写 → 收敛后再修剪。
     *
     * 异常语义（两段式，CLI / PHPDoc 一致）：
     * - **换入之前失败**（扫描、临时键写入、修剪、换入本身）：live 键全程未被触碰，旧池保留原样，
     *   异常向上抛（CLI 报「旧池保留，可重跑」）；临时键由 finally 清理 + 1 小时 TTL 双保险。
     * - **换入之后修复失败**（resync / 收敛后修剪）：池已切换为新池，异常只记 warning
     *   （不回报「旧池保留」），由每小时定时恢复（pruneAndRestore）收敛，且重建本身可重跑。
     *
     * TTL 语义：Redis RENAME 会把临时键的 1 小时 TTL 带到 live 键——换入必须与 PERSIST 同一 Lua
     * 原子完成，否则整池一小时后无故丢失。空海清掉 live 不残留旧池，重建期间的并发发布由 resync 补回。
     * 排序为重建时刻快照（近似最新），最终一致由换入后 resync 收敛。
     * 供 `php webman can:rebuild-pool` 与故障恢复使用。
     *
     * @param int $chunk 每批罐头数（1~5000）
     *
     * @return int 累积进临时键的公开罐头数（换入后受 keep_top 容量约束，池内可能更少）
     *
     * @throws Throwable 换入之前失败（旧池保留）；换入之后的修复失败只记 warning 不上抛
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
                // 空海：清掉 live 不残留旧池；重建期间的并发发布同样按窗口 resync 补回。
                // del 已发生，resync 失败属于「换入后修复失败」语义：只记 warning（定时恢复收敛），不向上抛
                $redis->command('del', [$live]);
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
            // 原子换入：单脚本内先校验临时键类型 → PERSIST 临时键（去掉 1h TTL）→ RENAME 换入
            // live 键。失败顺序设计使「脚本失败 ⇒ live 键未被触碰」恒成立：
            // - 临时键类型不是 zset（含键缺失）：error_reply 在任何写之前返回——不会用损坏的
            //   临时键覆盖 live 池；
            // - PERSIST 被拒绝 / 失败：RENAME 尚未执行，live 原样保留，临时键 TTL 原样保留；
            // - 正常路径：PERSIST 后 RENAME，live 键永久化且不带 TTL（RENAME 若把 TTL 带入
            //   live 则整池一小时后无故丢失，必须先永久化再换入，且须同一 Lua 原子完成）。
            // 脚本必须显式返回成功值（!==1 即抛）：命令级错误时 phpredis eval 返回 false，
            // 未检查会把换入失败误报为重建成功
            try {
                $swapped = $redis->command('eval', [
                    "local t = redis.call('TYPE', KEYS[1])\n"
                    . "if t['ok'] ~= 'zset' then\n"
                    . "  return redis.error_reply('rebuild temp key is not a zset')\n"
                    . "end\n"
                    . "redis.call('PERSIST', KEYS[1])\n"
                    . "redis.call('RENAME', KEYS[1], KEYS[2])\n"
                    . "return 1",
                    [$temp, $live],
                    2,
                ]);
            } catch (Throwable $e) {
                // 脚本级错误（类型冲突 / PERSIST 被拒绝等）发生在 RENAME 之前，live 未被触碰
                throw new RuntimeException('捞罐池重建换入失败（旧池保留，可重跑）', 0, $e);
            }
            if ($swapped !== 1) {
                // 抛出后由 finally 清理临时键；live 键未被触碰（换入前失败语义：旧池保留，可重跑）
                throw new RuntimeException('捞罐池重建换入失败（旧池保留，可重跑）');
            }
        } finally {
            // 换入前失败 / 中断路径清理临时键（成功时 rename 已移走临时键，del 为无害空操作）
            try {
                $redis->command('del', [$temp]);
            } catch (Throwable) {
                // 临时键另有 1 小时 TTL 兜底
            }
        }

        // ---- 换入已完成：以下为「换入后修复段」，失败只记 warning（已切换，可重跑 / 定时恢复收敛） ----
        try {
            $this->resyncRecent($seaId, $startedAt);
            // resync 可能再超 cap：收敛后再次修剪（与 pruneAndRestore 的「恢复后修剪」同序）
            $redis->command('zRemRangeByRank', [$live, 0, -($this->keepTop + 1)]);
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
