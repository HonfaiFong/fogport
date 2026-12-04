<?php

declare(strict_types=1);

namespace tests\Feature\Can;

use app\command\CanRebuildPoolCommand;
use app\exception\ErrorCode;
use app\Modules\Can\Model\Can;
use app\Modules\Can\Service\CanPool;
use app\Modules\Can\Service\CanService;
use app\Modules\Can\Service\CommentService;
use app\Modules\Can\Service\PoolSwapUncertainException;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use app\Modules\Safety\Service\ReportService;
use app\Modules\Safety\Service\TargetRegistry;
use app\process\Crontab;
use app\support\UuidV7;
use ArrayObject;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Webman\Context;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RedisException;
use RuntimeException;
use support\Container;
use tests\Support\HttpKernel;
use tests\Support\IdentityTestApp;
use tests\Support\InterceptLogs;
use Throwable;

/**
 * 随机捞罐候选池：评分公式、按 PG 状态投影、候选过滤（候选从 Redis 出、权限归 PG）、
 * 重复投递去重（Lua 认领）、多进程并发、修剪与恢复、按海重建、暗隐藏联动。
 * HTTP 边界（鉴权 / 限流 / 严格入参）在本文件一并覆盖。
 */
final class CanPoolTest extends CanTestCase
{
    private CanPool $pool;

    private CanService $cans;

    private CommentService $comments;

    private ReportService $reports;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeSea(1);
        $this->makeSea(2);

        $facade = $this->facade;
        $safety = Container::get(SafetyFacadeInterface::class);
        $secret = HttpKernel::SCOPED_TOKEN_SECRET;
        // 小参数便于断言：每批候选 200 / 最多 3 批 / seen TTL 7 天 / 每海保留 5 条 / 恢复窗口 120 分钟
        $this->pool = new CanPool($facade, $safety, 200, 3, 604800, 5, 120);
        $this->cans = new CanService($facade, $safety, $this->pool, $secret);
        $this->comments = new CommentService($facade, $safety, $this->cans, $this->pool, $secret);
        $this->reports = new ReportService(Container::get(TargetRegistry::class), $facade, (int) config('safety.auto_moderation_threshold'));

        $this->flushPoolKeys();
    }

    private function flushPoolKeys(): void
    {
        $redis = IdentityTestApp::redis();
        $keys = [];
        foreach (['sea:pool:*', 'user:seen:*'] as $pattern) {
            $found = $redis->command('keys', [$pattern]);
            if (is_array($found)) {
                $keys = array_merge($keys, $found);
            }
        }
        if ($keys === []) {
            return;
        }
        // keys() 返回带 fogport: 前缀的原始键名；带前缀连接的 del 会再次加前缀，
        // 原样回传等于删除从未生效（类型冲突键会跨用例残留），先剥掉再删
        $stripped = array_values(array_unique(array_map(
            static fn (string $key): string => str_starts_with($key, 'fogport:') ? substr($key, strlen('fogport:')) : $key,
            $keys,
        )));
        $redis->command('del', $stripped);
    }

    public function testScoreFormulaFollowsMatthewInverseRule(): void
    {
        $can = new Can(['reply_count' => 0, 'created_at' => '2026-12-01 00:00:00+00']);
        $base = (float) $can->created_at->timestamp;
        $this->assertSame($base + 14400.0, CanPool::score($can), '零回复 +4h 红利');

        $can->reply_count = 3;
        $this->assertSame($base - 5400.0, CanPool::score($can), '每回复 -1800 秒');

        $can->reply_count = 20;
        $this->assertSame($base - 21600.0, CanPool::score($can), '衰减封顶 6 小时');

        $can->reply_count = 100;
        $this->assertSame($base - 21600.0, CanPool::score($can), '超额回复不再加深衰减');
    }

    public function testProjectionFollowsPgStateAfterCommit(): void
    {
        $alice = $this->makeCanUser();
        $publicCan = $this->cans->createCan($alice['id'], 1, '公开罐', 'REAL', null);
        $privateCan = $this->cans->createCan($alice['id'], 1, '私有罐', 'REAL', null, 'PRIVATE');
        $redis = IdentityTestApp::redis();

        // 发布即投影：公开入池（零回复红利），私有不入池
        $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $publicCan['id']]));
        $this->assertSame(0, (int) $redis->command('zScore', ['sea:pool:1', $privateCan['id']]));

        // PG 状态变化后重投影：PRIVATE → 出池；恢复 PUBLIC → 回池
        $this->setVisibility($publicCan['id'], 'PRIVATE');
        $this->pool->projectById($publicCan['id']);
        $this->assertSame(0, (int) $redis->command('zScore', ['sea:pool:1', $publicCan['id']]));
        $this->setVisibility($publicCan['id'], 'PUBLIC');
        $this->pool->projectById($publicCan['id']);
        $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $publicCan['id']]));

        // 删除路径：作者软删后出池
        $this->cans->deleteCan($alice['id'], $privateCan['id']);
        $this->assertSame(0, (int) $redis->command('zScore', ['sea:pool:1', $privateCan['id']]));
    }

    public function testCommentCountChangeReprojectsScore(): void
    {
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $can = $this->cans->createCan($alice['id'], 1, '被回复的罐', 'REAL', null);
        $redis = IdentityTestApp::redis();
        $fresh = (float) $redis->command('zScore', ['sea:pool:1', $can['id']]);
        $created = Carbon::parse((string) DB::table('cans')->where('id', $can['id'])->value('created_at'))->timestamp;

        $this->comments->postComment($bob['id'], $can['id'], '一条评论', 'REAL', null);

        $decayed = (float) $redis->command('zScore', ['sea:pool:1', $can['id']]);
        $this->assertEqualsWithDelta($created - 1800.0, $decayed, 1.5, '回复后按新 reply_count 衰减重投影');
        $this->assertLessThan($fresh, $decayed);
    }

    public function testPickFiltersNonPublicOwnAndBlockedCandidatesFromRedis(): void
    {
        $alice = $this->makeCanUser();
        $carol = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $redis = IdentityTestApp::redis();

        // 唯一合法候选：carol 的公开罐（bob 与 carol 无拉黑）
        $allowed = $this->cans->createCan($carol['id'], 1, '合法候选', 'REAL', null);
        // 拉黑作者的候选：alice 的公开罐（bob 拉黑 alice）
        $blockedAuthorCan = $this->cans->createCan($alice['id'], 1, '拉黑作者的罐', 'REAL', null);
        $bobOwn = $this->cans->createCan($bob['id'], 1, 'bob 自己的罐', 'REAL', null);
        $this->blocks->blockUsersInternal($bob['id'], $alice['id'], 'CAN', '一条罐头');

        // 直接向池内投喂劣质候选（高分排前面）：私有 / 本人 / 不存在 / 拉黑作者；合法候选放最低分
        $private = $this->cans->createCan($alice['id'], 1, '私有罐', 'REAL', null, 'PRIVATE');
        $redis->command('zAdd', ['sea:pool:1', 999999, $private['id']]);
        $redis->command('zAdd', ['sea:pool:1', 999998, $bobOwn['id']]);
        $redis->command('zAdd', ['sea:pool:1', 999997, UuidV7::generate()]);
        $redis->command('zAdd', ['sea:pool:1', 999996, $blockedAuthorCan['id']]);
        $redis->command('zAdd', ['sea:pool:1', 0.5, $allowed['id']]);

        $item = $this->pool->pick($bob['id'], 1);
        $this->assertNotNull($item, '合法候选必须被捞到');
        $this->assertSame($allowed['id'], $item['id'], '劣质候选全部被 PG 复核拦下');

        // 只有真实认领的合法候选进入已捞集合；劣质候选不会被写进 seen；TTL 只在认领时续期
        $seen = (array) $redis->command('sMembers', ['user:seen:' . $bob['id']]);
        $this->assertSame([$allowed['id']], array_values($seen));
        $ttl = (int) $redis->command('ttl', ['user:seen:' . $bob['id']]);
        $this->assertGreaterThan(0, $ttl);
        $this->assertLessThanOrEqual(604800, $ttl);
    }

    public function testDuplicateDeliveryIsBlockedBySeenSet(): void
    {
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $this->cans->createCan($alice['id'], 1, '唯一候选', 'REAL', null);

        $first = $this->pool->pick($bob['id'], 1);
        $this->assertNotNull($first);
        $this->assertNull($this->pool->pick($bob['id'], 1), '同一用户不重复收到同一罐');

        // 别的用户不受 bob 的已捞集合影响
        $carol = $this->makeCanUser();
        $this->assertNotNull($this->pool->pick($carol['id'], 1), '不同用户各自去重');
    }


    /** 小容量池（每批 2、最多 3 批，总扫描预算 6）便于逐批断言 */
    private function smallPool(): CanPool
    {
        return new CanPool(
            $this->facade,
            Container::get(SafetyFacadeInterface::class),
            2,
            3,
            604800,
            5,
            120,
        );
    }

    /** 首批全部已捞过（seen）时在总预算内推进下一批，而不是按耗尽返回 */
    public function testPickAdvancesToNextBatchWhenFirstBatchIsFullySeen(): void
    {
        $author = $this->makeCanUser();
        $reader = $this->makeCanUser();
        $pool = $this->smallPool();
        $a = $this->cans->createCan($author['id'], 1, '最旧', 'REAL', null)['id'];
        $b = $this->cans->createCan($author['id'], 1, '次新', 'REAL', null)['id'];
        $c = $this->cans->createCan($author['id'], 1, '最新', 'REAL', null)['id'];

        // 分数从新到旧递减：第一批 = {c, b}，第二批 = {a}
        $first = $pool->pick($reader['id'], 1);
        $second = $pool->pick($reader['id'], 1);
        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertEqualsCanonicalizing([$b, $c], [$first['id'], $second['id']], '前两捞消费完第一批');

        $third = $pool->pick($reader['id'], 1);
        $this->assertNotNull($third, '第一批全部已 seen 时必须推进到第二批');
        $this->assertSame($a, $third['id'], '第三捞拿到第二批候选');

        // 滑动 TTL：认领续期后整集合仍在 7 天窗口内
        $ttl = (int) IdentityTestApp::redis()->command('ttl', [CanPool::seenKey($reader['id'])]);
        $this->assertGreaterThan(0, $ttl);
        $this->assertLessThanOrEqual(604800, $ttl);
    }

    /** 首批全部被 PG 过滤（拉黑作者）时推进下一批；被过滤的候选不进 seen */
    public function testPickAdvancesWhenFirstBatchIsFullyFilteredByPg(): void
    {
        $author = $this->makeCanUser();
        $blocked = $this->makeCanUser();
        $reader = $this->makeCanUser();
        $pool = $this->smallPool();
        $redis = IdentityTestApp::redis();

        // 合法罐最旧（分数最低，落第二批）；两个拉黑作者的罐更新（霸占第一批）
        $good = $this->cans->createCan($author['id'], 1, '合法罐', 'REAL', null)['id'];
        $this->cans->createCan($blocked['id'], 1, '黑名单罐一', 'REAL', null);
        $this->cans->createCan($blocked['id'], 1, '黑名单罐二', 'REAL', null);
        $this->blocks->blockUsersInternal($reader['id'], $blocked['id'], 'CAN', '一条罐头');

        $item = $pool->pick($reader['id'], 1);
        $this->assertNotNull($item, '首批全被 PG 过滤后必须推进到下一批');
        $this->assertSame($good, $item['id']);
        $this->assertSame([$good], (array) $redis->command('sMembers', [CanPool::seenKey($reader['id'])]), '被过滤的候选不会写进 seen');
    }

    /** 总扫描预算（每批 2 × 最多 3 批 = 6）：池尾第 7 罐即使完全合法也不进入本次搜索 */
    public function testPickNeverScansBeyondTotalBudget(): void
    {
        $author = $this->makeCanUser();
        $reader = $this->makeCanUser();
        $pool = $this->smallPool();
        $ids = [];
        for ($i = 0; $i < 7; $i++) {
            $ids[] = $this->cans->createCan($author['id'], 1, "预算罐 $i", 'REAL', null)['id'];
        }

        $picked = [];
        while (($item = $pool->pick($reader['id'], 1)) !== null) {
            $picked[] = $item['id'];
            $this->assertLessThanOrEqual(6, count($picked), '预算耗尽后必须返回 null');
        }

        $this->assertCount(6, $picked, '总预算 = 2×3 = 6');
        // 第 7 罐 = 最早创建（分数最低、池尾）：从未进入候选，也未进 seen
        $this->assertEqualsCanonicalizing(array_slice(array_reverse($ids), 0, 6), $picked, '捞到的正是池顶 6 罐');
        $redis = IdentityTestApp::redis();
        $seen = (array) $redis->command('sMembers', [CanPool::seenKey($reader['id'])]);
        $this->assertEqualsCanonicalizing($picked, array_values($seen), '已捞集合与实际投递一致');
        $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $ids[0]]), '池尾第 7 罐在池中且完全合法——只是预算把它排除');
        $this->assertNotContains($ids[0], $seen, '第 7 罐未被认领');
    }

    /** 连续捞取耗尽：部分批（池小于批容量）也稳定收敛为 null，不出现空结果振荡 */
    public function testConsecutivePicksExhaustThenStablyReturnNull(): void
    {
        $author = $this->makeCanUser();
        $reader = $this->makeCanUser();
        $pool = $this->smallPool();
        for ($i = 0; $i < 3; $i++) {
            $this->cans->createCan($author['id'], 1, "耗尽罐 $i", 'REAL', null);
        }

        for ($i = 0; $i < 3; $i++) {
            $this->assertNotNull($pool->pick($reader['id'], 1), "第 " . ($i + 1) . ' 捞应有结果');
        }
        $this->assertNull($pool->pick($reader['id'], 1), '真实耗尽返回 null');
        $this->assertNull($pool->pick($reader['id'], 1), '连续耗尽保持 null（无振荡）');

        // 空池同样稳定 null（边界：zRevRange 直接为空）
        $this->makeSea(9);
        $this->assertNull($pool->pick($reader['id'], 9), '空池返回 null');
    }



    /** 临时键写入遇命令级错误（WRONGTYPE）→ 换入前失败：旧池原样保留、临时键被清理 */
    public function testRebuildTempWriteCommandFailureKeepsLivePoolIntact(): void
    {
        $author = $this->makeCanUser();
        $facade = $this->facade;
        $safety = Container::get(SafetyFacadeInterface::class);
        $existing = $this->cans->createCan($author['id'], 1, '既有罐', 'REAL', null)['id'];
        $redis = IdentityTestApp::redis();
        $drift = UuidV7::generate();
        $redis->command('zAdd', ['sea:pool:1', 88888, $drift]);

        // 故障注入：先把临时键写成 String，再走正常批量写入路径 → ZADD WRONGTYPE → 显式 DENIED
        $pool = new readonly class($facade, $safety, 200, 3, 604800, 5, 120) extends CanPool {
            protected function writeTempChunk(string $temp, iterable $cans): void
            {
                IdentityTestApp::redis()->command('set', [$temp, 'not-a-zset']);
                parent::writeTempChunk($temp, $cans);
            }
        };

        try {
            $pool->rebuildSea(1);
            $this->fail('临时键写入的命令级错误必须抛出（换入前失败）');
        } catch (RuntimeException $e) {
            $this->assertSame('捞罐池重建临时键写入失败（Redis 命令错误，旧池保留，可重跑）', $e->getMessage());
        }

        $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $existing]), '失败后既有成员保留');
        $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $drift]), 'live 池未被破坏');
        $this->assertSame([], (array) $redis->command('keys', ['sea:pool:1:rebuild:*']), '临时键已被 finally 清理');
    }

    /**
     * 直接测试 CanPool::WRITE_TEMP_SCRIPT 与 SWAP_SCRIPT：
     * - WRITE_TEMP_SCRIPT：缺少 EXPIRE ACL 时在首次 ZADD 前即拒绝，不留下 TTL=-1 孤儿键；5000 条分片写入正常通过并带有限 TTL；
     * - SWAP_SCRIPT：类型冲突返回 'NOT_SWAPPED'；正常路径单源 ZUNIONSTORE 清除 live 既有 TTL（TTL=-1）并清理临时键；
     *   ZUNIONSTORE 被 ACL 拒绝返回 'NOT_SWAPPED' 且临时键 TTL 原样保留；DEL 被拒时换入仍成功且临时键保留有限 TTL。
     */
    public function testSwapScriptFailsClosedOnTypeConflictAndAclDenial(): void
    {
        $redis = IdentityTestApp::redis();
        $script = CanPool::SWAP_SCRIPT;
        $writeScript = CanPool::WRITE_TEMP_SCRIPT;
        $live = 'sea:pool:swap-live';
        $temp = 'sea:pool:swap-temp';

        // --- 类型冲突：String 临时键 ---
        $redis->command('zAdd', [$live, 9, 'live-member']);
        $redis->command('set', [$temp, 'corrupt']);
        $this->assertSame('NOT_SWAPPED', $redis->command('eval', [$script, [$temp, $live], 2]), '类型冲突必须显式返回 NOT_SWAPPED');
        $this->assertSame(\Redis::REDIS_ZSET, (int) $redis->command('type', [$live]), 'live 键仍是 ZSET（未被 String 临时键覆盖）');
        $this->assertSame(\Redis::REDIS_STRING, (int) $redis->command('type', [$temp]), '临时键原样保留（finally 清理路径兜底）');

        // --- 正常路径：live 原带 TTL=120，单源 ZUNIONSTORE 复制临时池至 live 后清除正式键 TTL（-1）并清掉临时键 ---
        $redis->command('del', [$live, $temp]);
        $redis->command('zAdd', [$live, 9, 'old-member']);
        $redis->command('expire', [$live, 120]);
        $redis->command('zAdd', [$temp, 5.25, 'new-member']);
        $redis->command('expire', [$temp, 3600]);
        $this->assertSame('SWAPPED', $redis->command('eval', [$script, [$temp, $live], 2]));
        $this->assertSame(['new-member' => 5.25], (array) $redis->command('zRange', [$live, 0, -1, true]), '换入后 live 为新池且分数保真');
        $this->assertSame(-1, (int) $redis->command('ttl', [$live]), '*STORE 必须清除正式键原有 TTL');
        $this->assertSame(0, (int) $redis->command('exists', [$temp]), '临时键随脚本内 DEL 消失');

        // --- WRITE_TEMP_SCRIPT 5000 条大批量写入：避开 Lua 5.1 unpack 栈上限 ---
        $bulkKey = 'sea:pool:bulk-temp';
        $bulkArgs = [$bulkKey, '3600'];
        for ($i = 0; $i < 5000; $i++) {
            $bulkArgs[] = (string) (1700000000 + $i);
            $bulkArgs[] = 'bulk-' . $i;
        }
        $this->assertSame('OK', $redis->command('eval', [$writeScript, $bulkArgs, 1]));
        $this->assertSame(5000, (int) $redis->command('zCard', [$bulkKey]));
        $this->assertGreaterThan(0, (int) $redis->command('ttl', [$bulkKey]));
        $redis->command('del', [$bulkKey]);

        // --- ACL 测试：ZUNIONSTORE 被拒 / DEL 被拒但 ZUNIONSTORE 成功 / 缺 EXPIRE 禁止首次 ZADD ---
        $redis->command('zAdd', [$temp, 7, 'pending-member']);
        $redis->command('expire', [$temp, 3600]);
        $admin = $redis->client();
        $restricted = null;
        $noDel = null;
        $noExpire = null;
        try {
            $restricted = $this->createAclRedisClient(
                $admin,
                'fogport_swap_deny',
                'swap-deny-pwd',
                ['~fogport:*', '+eval', '+type', '+zcard', '+ping', '+select'],
            );
            $this->assertSame('NOT_SWAPPED', $restricted->eval($script, [$temp, $live], 2), 'ZUNIONSTORE 无权必须返回 NOT_SWAPPED');
            $this->assertSame(['new-member'], (array) $redis->command('zRange', [$live, 0, -1]), 'live 未被换入');
            $this->assertGreaterThan(0, (int) $redis->command('ttl', [$temp]), 'ZUNIONSTORE 被拒时临时键 TTL 原样保留');

            // DEL 被拒但 ZUNIONSTORE 有权：live 照常替换且清除旧 TTL，临时源仍保留有限 TTL
            $redis->command('expire', [$live, 120]);
            $noDel = $this->createAclRedisClient(
                $admin,
                'fogport_swap_nodel',
                'swap-nodel-pwd',
                ['~fogport:*', '+eval', '+type', '+zcard', '+zunionstore', '+ping', '+select'],
            );
            $this->assertSame('SWAPPED', $noDel->eval($script, [$temp, $live], 2));
            $this->assertSame(['pending-member'], (array) $redis->command('zRange', [$live, 0, -1]));
            $this->assertSame(-1, (int) $redis->command('ttl', [$live]), '*STORE 清除正式键 TTL');
            $this->assertGreaterThan(0, (int) $redis->command('ttl', [$temp]), 'DEL 被拒时临时源仍保留有限 TTL');

            // WRITE_TEMP_SCRIPT：有 +zadd 但无 +expire 时必须在首次 ZADD 前拒绝，绝不生成 TTL=-1 键
            $noExpireTarget = 'sea:pool:no-expire-temp';
            $redis->command('del', [$noExpireTarget]);
            $noExpire = $this->createAclRedisClient(
                $admin,
                'fogport_write_noexpire',
                'write-noexp-pwd',
                ['~fogport:*', '+eval', '+zadd', '+ping', '+select'],
            );
            $this->assertSame('DENIED', $noExpire->eval($writeScript, [$noExpireTarget, '3600', '100', 'member-1'], 1));
            $this->assertSame(0, (int) $redis->command('exists', [$noExpireTarget]), 'EXPIRE 预检拒收前绝不执行首次 ZADD');
        } finally {
            foreach (['fogport_swap_deny', 'fogport_swap_nodel', 'fogport_write_noexpire'] as $aclUser) {
                try {
                    $admin->rawCommand('ACL', 'DELUSER', $aclUser);
                } catch (Throwable) {
                }
            }
            $restricted?->close();
            $noDel?->close();
            $noExpire?->close();
            $redis->command('del', [$live, $temp, 'sea:pool:no-expire-temp']);
        }
    }

    /** 滑动 TTL：认领时把已缩短的 seen 集合续期回满窗口；耗尽不续期（TTL 保持缩短值） */
    public function testSeenTtlRenewsOnlyOnActualClaimAndExhaustionDoesNotRenew(): void
    {
        $author = $this->makeCanUser();
        $reader = $this->makeCanUser();
        $pool = $this->smallPool();
        $redis = IdentityTestApp::redis();
        $seenKey = CanPool::seenKey($reader['id']);
        $this->cans->createCan($author['id'], 1, '唯一候选', 'REAL', null);

        // 首捞认领（TTL 设为满窗口），随后主动缩短，验证下一次认领续期
        $this->assertNotNull($pool->pick($reader['id'], 1));
        $redis->command('expire', [$seenKey, 100]);

        $this->assertNull($pool->pick($reader['id'], 1), '耗尽（无候选可认领）不得续期');
        $ttlAfterExhaustion = (int) $redis->command('ttl', [$seenKey]);
        $this->assertLessThanOrEqual(100, $ttlAfterExhaustion, '耗尽路径不写 seen，TTL 保持缩短值');

        // 认领路径续期：新罐发布后再次捞取，TTL 回到满窗口（604800）
        $second = $this->cans->createCan($author['id'], 1, '新候选', 'REAL', null);
        $item = $pool->pick($reader['id'], 1);
        $this->assertSame($second['id'], $item['id']);
        $ttlAfterClaim = (int) $redis->command('ttl', [$seenKey]);
        $this->assertGreaterThan(100, $ttlAfterClaim, '实际认领必须续期');
        $this->assertLessThanOrEqual(604800, $ttlAfterClaim);
        $this->assertGreaterThan(604600, $ttlAfterClaim, '续期按完整 seen TTL 窗口重置');
    }


    /**
     * 同一捞取请求内的满批后池增长：初始池恰好 2 条（等于批容量 2，属于满批而非短批），
     * 在首批 Redis 读取返回后、第二批读取之前向池中插入新候选（通过在 Context 层装饰
     * support\Redis 连接记录读取窗口并注入增长，不为测试扩展生产接口）。
     * 断言：满批时同请求继续推进固定窗口 [0,1]→[2,3]，增长候选被第二批读到并认领。
     */
    public function testSameRequestFullBatchContinuationServesGrowthFromNextFixedWindow(): void
    {
        $author = $this->makeCanUser();
        $reader = $this->makeCanUser();
        $pool = $this->smallPool(); // 每批 2、最多 3 批
        $redis = IdentityTestApp::redis();
        // 增长候选是「先创建、池投影后被移出」的真实罐头（PG 复核必须通过）；后创建的两罐
        // 更新（分数更高），恰好占满首批窗口 [0,1]（2 条 = 批容量 2）
        $growthA = $this->cans->createCan($author['id'], 1, '同请求满批增长罐一', 'REAL', null)['id'];
        $growthB = $this->cans->createCan($author['id'], 1, '同请求满批增长罐二', 'REAL', null)['id'];
        $first = $this->cans->createCan($author['id'], 1, '满批旧罐一', 'REAL', null)['id'];
        $second = $this->cans->createCan($author['id'], 1, '满批旧罐二', 'REAL', null)['id'];
        // 读者已捞过初始两罐：首批全部已 seen，满批必须推进第二批
        $redis->command('sAdd', array_merge([CanPool::seenKey($reader['id'])], [$first, $second]));
        // 模拟「增长尚未发生」的起点：池中移出两个增长候选
        $redis->command('zRem', ['sea:pool:1', $growthA, $growthB]);

        $growth = [
            [1.0, $growthA],
            [0.5, $growthB],
        ];
        $windows = new ArrayObject([]);
        HttpKernel::boot(); // support\Redis 按 config('redis') 构建管理器，需先装载配置
        $manager = \support\Redis::instance();
        $real = $manager->connection('default');
        $decorated = new class($real, $windows, $growth) extends PhpRedisConnection {
            public function __construct($real, public ArrayObject $windows, public array $growth)
            {
                parent::__construct($real->client());
            }

            public function command($method, array $parameters = [])
            {
                if ($method !== 'zRevRange') {
                    return $this->client->{$method}(...$parameters);
                }
                $this->windows->append([(int) $parameters[1], (int) $parameters[2]]);
                $result = $this->client->zRevRange(...$parameters);
                // 模拟「首批已返回、PG 复核尚未结束」时池内出现的新增候选
                if ((int) $parameters[1] === 0) {
                    foreach ($this->growth as [$score, $member]) {
                        $this->client->zAdd($parameters[0], $score, $member);
                    }
                }

                return $result;
            }
        };
        Context::set('redis.connections.default', $decorated);
        try {
            $item = $pool->pick($reader['id'], 1);
        } finally {
            Context::set('redis.connections.default', null);
        }

        $this->assertNotNull($item, '满批时同请求内的新增候选必须被下一固定窗口读到');
        $this->assertContains($item['id'], [$growthA, $growthB], '捞到的是注入的增长候选');
        // 窗口记录：第一批 [0,1]、第二批 [2,3]，恰好各读一次（无重复读取、无越界窗口）
        $this->assertSame([[0, 1], [2, 3]], array_values((array) $windows), '固定窗口按偏移各读一次');
        $seen = (array) $redis->command('sMembers', [CanPool::seenKey($reader['id'])]);
        $this->assertEqualsCanonicalizing([$first, $second, $item['id']], array_values($seen), '初始两罐与增长候选都已认领');
    }

    /**
     * 真短批快照语义（1 条 / 批容量 2）：首次 zRevRange([0,1]) 仅返回 1 条（< 批容量 2，
     * 说明当时已扫到池尾），返回后即使同请求内向池注入新候选，本次 pick 也不再发后续窗口、
     * 立即停止并返回 null；下一请求重新从池顶读取时正常捞到新增候选。
     */
    public function testShortBatchStopsSameRequestAndGrowthIsServedByNextRequest(): void
    {
        $author = $this->makeCanUser();
        $reader = $this->makeCanUser();
        $pool = $this->smallPool(); // 每批 2、最多 3 批
        $redis = IdentityTestApp::redis();

        $growth = $this->cans->createCan($author['id'], 1, '短批后新增罐', 'REAL', null)['id'];
        $only = $this->cans->createCan($author['id'], 1, '真短批唯一旧罐', 'REAL', null)['id'];
        $redis->command('sAdd', [CanPool::seenKey($reader['id']), $only]);
        // 池起点只有 1 条（< 批容量 2）：真正的短批
        $redis->command('zRem', ['sea:pool:1', $growth]);
        $this->assertSame(1, (int) $redis->command('zCard', ['sea:pool:1']));

        $state = new ArrayObject(['windows' => [], 'injected' => false]);
        HttpKernel::boot();
        $real = \support\Redis::instance()->connection('default');
        $decorated = new class($real, $state, $growth) extends PhpRedisConnection {
            public function __construct($real, public ArrayObject $state, private readonly string $growth)
            {
                parent::__construct($real->client());
            }

            public function command($method, array $parameters = [])
            {
                if ($method !== 'zRevRange') {
                    return parent::command($method, $parameters);
                }
                $windows = $this->state['windows'];
                $windows[] = [(int) $parameters[1], (int) $parameters[2]];
                $this->state['windows'] = $windows;

                $result = parent::command($method, $parameters);
                // 同一次请求的首次范围返回后立即加入新候选（不延长本次循环，不突破快照停止语义）
                if (!$this->state['injected']) {
                    $this->state['injected'] = true;
                    $this->client->zAdd($parameters[0], 1.0, $this->growth);
                }

                return $result;
            }
        };

        Context::set('redis.connections.default', $decorated);
        try {
            $firstAttempt = $pool->pick($reader['id'], 1);
            $firstWindows = $state['windows'];

            $state['windows'] = [];
            $nextAttempt = $pool->pick($reader['id'], 1);
            $nextWindows = $state['windows'];
        } finally {
            Context::set('redis.connections.default', null);
        }

        $this->assertNull($firstAttempt, '真短批扫到池尾后本请求必须立即停止并返回 null');
        $this->assertSame([[0, 1]], $firstWindows, '真短批只读一次 [0,1]，绝不再发 [2,3] 或重扫');
        $this->assertNotNull($nextAttempt, '下一请求必须能读到新增候选');
        $this->assertSame($growth, $nextAttempt['id']);
        $this->assertSame([[0, 1]], $nextWindows, '下一请求按固定窗口从池顶读取');
        $seen = (array) $redis->command('sMembers', [CanPool::seenKey($reader['id'])]);
        $this->assertEqualsCanonicalizing([$only, $growth], array_values($seen));
    }

    /** 生产默认预算（3×200=600）：第 601 条即使完全合法也绝不进入本次搜索 */
    public function testProductionBudgetNeverScansThe601stCandidate(): void
    {
        $author = $this->makeCanUser();
        $reader = $this->makeCanUser();
        $redis = IdentityTestApp::redis();
        $this->pool = new CanPool($this->facade, Container::get(SafetyFacadeInterface::class), 200, 3, 604800, 5, 120);

        // 601 个合法候选：分数从新到旧递减，池尾第 601 条（最早创建）完全合法
        $ids = [];
        for ($i = 0; $i < 601; $i++) {
            $ids[] = $this->cans->createCan($author['id'], 1, "预算罐 $i", 'REAL', null)['id'];
        }
        $oldest = $ids[0];
        // 预置 seen：池顶 600 条全部已捞过（模拟长尾用户），第 601 条从未看过
        $top600 = array_slice(array_reverse($ids), 0, 600);
        $redis->command('sAdd', array_merge([CanPool::seenKey($reader['id'])], $top600));

        // 一次捞取最多推进 3 个固定窗口（0-199 / 200-399 / 400-599），全部已 seen → 预算耗尽返回 null；
        // 第 601 条位于偏移 600，从不进入任何窗口
        $this->assertNull($this->pool->pick($reader['id'], 1), '预算耗尽按候选耗尽返回');
        $seen = (array) $redis->command('sMembers', [CanPool::seenKey($reader['id'])]);
        $this->assertCount(600, $seen, '第 601 条未被认领');
        $this->assertNotContains($oldest, $seen);
        $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $oldest]), '第 601 条在池中且完全合法——只是预算把它排除');

        // 捞取路径对其他用户依然正常工作（证明只是预算排除而非候选失效或池损坏）
        $fresh = $this->makeCanUser();
        $this->assertNotNull($this->pool->pick($fresh['id'], 1), '其他用户照常从池顶捞取');
    }

    /**
     * 短批窗口与请求间池增长（同请求真短批交错见 testShortBatchStopsSameRequestAndGrowthIsServedByNextRequest，
     * 同请求满批继续见 testSameRequestFullBatchContinuationServesGrowthFromNextFixedWindow）：
     * 部分批不放大读取范围，池增长后按固定窗口命中新增候选。
     */
    public function testShortBatchDoesNotEnlargeWindowsAndGrowthIsServedByFixedWindows(): void
    {
        $author = $this->makeCanUser();
        $reader = $this->makeCanUser();
        $pool = $this->smallPool(); // 每批 2、最多 3 批
        $redis = IdentityTestApp::redis();

        // 池只有 1 条（< 批容量）：短批覆盖全部池，全 seen 后即确认耗尽
        $only = $this->cans->createCan($author['id'], 1, '短批罐', 'REAL', null)['id'];
        $this->assertNotNull($pool->pick($reader['id'], 1));
        $this->assertNull($pool->pick($reader['id'], 1), '短批全 seen 后耗尽，不产生越界读取');

        // 请求间池增长：新增高分候选进入第一批窗口（旧 seen 不影响新候选认领）
        $newer = $this->cans->createCan($author['id'], 1, '增长罐', 'REAL', null);
        $item = $pool->pick($reader['id'], 1);
        $this->assertSame($newer['id'], $item['id'], '固定窗口按偏移命中增长后的新候选');
        $seen = (array) $redis->command('sMembers', [CanPool::seenKey($reader['id'])]);
        $this->assertEqualsCanonicalizing([$only, $newer['id']], array_values($seen));
    }

    /** 合成错误（WRONGTYPE）：候选读取的命令级错误必须抛出统一失败，绝不误报为空池 */
    public function testPickThrowsUnifiedFailureWhenCandidateReadFails(): void
    {
        $reader = $this->makeCanUser();
        $pool = $this->smallPool();
        $redis = IdentityTestApp::redis();
        // 把池键写成 String：zRevRange 遇 WRONGTYPE 返回 false（而非空数组）
        $redis->command('set', ['sea:pool:1', 'not-a-zset']);

        try {
            $pool->pick($reader['id'], 1);
            $this->fail('命令级 Redis 错误必须抛出，而不是被当作空池');
        } catch (RuntimeException $e) {
            $this->assertSame('捞罐候选读取失败（Redis 命令错误）', $e->getMessage(), '错误输出不含服务地址 / 凭据 / 业务原文');
        }
    }

    /** 合成错误（WRONGTYPE）：认领脚本的错误必须抛出统一失败，绝不误报为「全部已捞过」 */
    public function testPickThrowsUnifiedFailureWhenClaimScriptFails(): void
    {
        $author = $this->makeCanUser();
        $reader = $this->makeCanUser();
        $pool = $this->smallPool();
        $redis = IdentityTestApp::redis();
        $this->cans->createCan($author['id'], 1, '合法候选', 'REAL', null);
        // 把 seen 键写成 List：Lua 内 SADD 遇 WRONGTYPE → eval 返回 false
        $redis->command('lPush', [CanPool::seenKey($reader['id']), 'not-a-set']);

        try {
            $pool->pick($reader['id'], 1);
            $this->fail('脚本级 Redis 错误必须抛出，而不是被当作全部已捞过');
        } catch (RuntimeException $e) {
            $this->assertSame('捞罐候选认领失败（Redis 脚本错误）', $e->getMessage(), '错误输出不含服务地址 / 凭据 / 业务原文');
        }
    }

    /** 合成错误：换入失败必须抛出并保留旧池，命令不得把失败报成重建成功 */
    public function testRebuildSwapFailureThrowsAndKeepsLivePoolIntact(): void
    {
        $author = $this->makeCanUser();
        $facade = $this->facade;
        $safety = Container::get(SafetyFacadeInterface::class);
        $existing = $this->cans->createCan($author['id'], 1, '既有罐', 'REAL', null)['id'];
        $redis = IdentityTestApp::redis();
        $drift = UuidV7::generate();
        $redis->command('zAdd', ['sea:pool:1', 88888, $drift]);

        // 故障注入：扫描照常计数，但临时键从不写入 → 临时键缺失 → 换入脚本返回 NOT_SWAPPED
        $pool = new readonly class($facade, $safety, 200, 3, 604800, 5, 120) extends CanPool {
            protected function writeTempChunk(string $temp, iterable $cans): void
            {
                // 不写入：临时键不存在，换入必然失败
            }
        };

        try {
            $pool->rebuildSea(1);
            $this->fail('换入失败必须抛出，而不是继续按成功统计');
        } catch (RuntimeException $e) {
            // TYPE / ZCARD / ZUNIONSTORE 失败都在 live 写入之前：统一收口为「旧池保留」
            $this->assertSame('捞罐池重建换入失败（旧池保留，可重跑）', $e->getMessage());
        }

        // live 键原样保留（既有成员 + 漂移成员），临时键已被 finally 清理
        $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $existing]), '失败后既有成员保留');
        $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $drift]), '失败后 live 池不被破坏');
        $this->assertSame([], (array) $redis->command('keys', ['sea:pool:1:rebuild:*']), '临时键已被清理');
    }

    /**
     * 真实 Redis 7 ACL 拒绝 EXPIRE 写入权限与同时拒绝 ZUNIONSTORE+DEL：
     * - EXPIRE 被拒（即使有 +zadd）：WRITE_TEMP_SCRIPT 在首次 ZADD 前即拒收，live 原样且不生成无 TTL 临时键；
     * - ZUNIONSTORE 与 DEL 同被拒（保留临时键写入所需的 +expire）：SWAP_SCRIPT 返回 'NOT_SWAPPED'，
     *   live 原样；即使 finally DEL 也失败，临时键仍保持有限 TTL（>0，绝不变成 -1 永久残留）。
     */
    public function testRebuildAclDenialsPreserveLivePoolAndTemporaryKeyTtl(): void
    {
        $author = $this->makeCanUser();
        $existing = $this->cans->createCan($author['id'], 1, '既有罐', 'REAL', null)['id'];
        $redis = IdentityTestApp::redis();
        $drift = UuidV7::generate();
        $redis->command('zAdd', ['sea:pool:1', 88888, $drift]);

        HttpKernel::boot();
        $admin = $redis->client();
        $noExpireClient = null;
        $noSwapDelClient = null;

        try {
            // 1) EXPIRE 被拒（有 +zadd 无 +expire）：首次 ZADD 前即由 acl_check_cmd 拦下，不落出 TTL=-1 临时键
            $noExpireClient = $this->createAclRedisClient(
                $admin,
                'fogport_rb_noexpire',
                'rb-ne-pwd',
                ['~fogport:*', '+eval', '+type', '+zcard', '+zadd', '+zremrangebyrank', '+zunionstore', '+del', '+ping', '+select'],
            );
            $noExpireConn = new PhpRedisConnection($noExpireClient);

            Context::set('redis.connections.default', $noExpireConn);
            try {
                try {
                    $this->pool->rebuildSea(1);
                    $this->fail('EXPIRE 被拒必须抛出换入前失败');
                } catch (RuntimeException $e) {
                    $this->assertNotInstanceOf(PoolSwapUncertainException::class, $e);
                    $this->assertStringContainsString('旧池保留', $e->getMessage());
                }
                $tester = new CommandTester(new CanRebuildPoolCommand());
                $this->assertSame(Command::FAILURE, $tester->execute(['--sea' => '1']));
                $this->assertStringContainsString('旧池保留', $tester->getDisplay());
            } finally {
                Context::set('redis.connections.default', null);
            }
            $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $existing]));
            $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $drift]));
            $this->assertSame([], (array) $redis->command('keys', ['sea:pool:1:rebuild:*']), 'EXPIRE 无权不得创建无 TTL 临时键');

            // 2) ZUNIONSTORE 与 DEL 同被拒（保留临时键写入所需的 +expire，临时键全程保持有限 TTL）
            $noSwapDelClient = $this->createAclRedisClient(
                $admin,
                'fogport_rb_noswapdel',
                'rb-nsd-pwd',
                ['~fogport:*', '+eval', '+type', '+zcard', '+zadd', '+expire', '+zremrangebyrank', '+ping', '+select'],
            );
            $noSwapDelConn = new PhpRedisConnection($noSwapDelClient);

            Context::set('redis.connections.default', $noSwapDelConn);
            try {
                try {
                    $this->pool->rebuildSea(1);
                    $this->fail('ZUNIONSTORE 被拒必须抛出换入前失败');
                } catch (RuntimeException $e) {
                    $this->assertNotInstanceOf(PoolSwapUncertainException::class, $e);
                    $this->assertStringContainsString('旧池保留', $e->getMessage());
                }
                $tester = new CommandTester(new CanRebuildPoolCommand());
                $this->assertSame(Command::FAILURE, $tester->execute(['--sea' => '1']));
                $this->assertStringContainsString('旧池保留', $tester->getDisplay());
            } finally {
                Context::set('redis.connections.default', null);
            }

            $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $existing]));
            $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $drift]));
            $tempKeys = (array) $redis->command('keys', ['sea:pool:1:rebuild:*']);
            $this->assertNotEmpty($tempKeys, 'DEL 被拒时临时键会滞留，等待 TTL 过期');
            foreach ($tempKeys as $rawKey) {
                $logical = str_starts_with($rawKey, 'fogport:') ? substr($rawKey, strlen('fogport:')) : $rawKey;
                $ttl = (int) $redis->command('ttl', [$logical]);
                $this->assertGreaterThan(0, $ttl, 'ZUNIONSTORE 被拒后临时键必须保持有限 TTL，绝不能永久残留为 -1');
            }
        } finally {
            foreach (['fogport_rb_noexpire', 'fogport_rb_noswapdel'] as $aclUser) {
                try {
                    $admin->rawCommand('ACL', 'DELUSER', $aclUser);
                } catch (Throwable) {
                }
            }
            $noExpireClient?->close();
            $noSwapDelClient?->close();
        }
    }

    /**
     * 服务端已执行换入但客户端未收到回复（如 read error 或驱动返回 false）：
     * 应用层抛 PoolSwapUncertainException、CLI 输出「换入结果未确认」且严禁保证「旧池保留」。
     */
    public function testRebuildReportsUncertainOutcomeWhenClientMissesExecutedSwapReply(): void
    {
        $author = $this->makeCanUser();
        $fresh = $this->cans->createCan($author['id'], 1, '新池罐', 'REAL', null)['id'];
        $redis = IdentityTestApp::redis();
        HttpKernel::boot();
        $real = \support\Redis::instance()->connection('default');

        foreach (['throw_read_error', 'return_false'] as $mode) {
            $drift = UuidV7::generate();
            $redis->command('del', ['sea:pool:1']);
            $redis->command('zAdd', ['sea:pool:1', 88888, $drift]);

            $decorated = new class($real, $mode) extends PhpRedisConnection {
                public function __construct($real, private readonly string $mode)
                {
                    parent::__construct($real->client());
                }

                public function command($method, array $parameters = [])
                {
                    $result = parent::command($method, $parameters);
                    if (strtolower($method) === 'eval' && ($parameters[0] ?? null) === CanPool::SWAP_SCRIPT) {
                        // 真实 Redis 已原子换入；模拟客户端随后未收到回复
                        if ($this->mode === 'throw_read_error') {
                            throw new RedisException('read error on connection');
                        }

                        return false;
                    }

                    return $result;
                }
            };

            Context::set('redis.connections.default', $decorated);
            try {
                try {
                    $this->pool->rebuildSea(1);
                    $this->fail("模式 {$mode} 必须抛出换入结果未确认异常");
                } catch (PoolSwapUncertainException $e) {
                    $this->assertStringContainsString('换入结果未确认', $e->getMessage());
                    $this->assertStringNotContainsString('旧池保留', $e->getMessage());
                }
                // 真实 Redis 上的 live 已被换入，说明不得报错为「旧池保留」
                $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $fresh]));
                $this->assertSame(0, (int) $redis->command('zScore', ['sea:pool:1', $drift]));
                $this->assertSame(-1, (int) $redis->command('ttl', ['sea:pool:1']));

                // 重埋旧成员并用 CLI 验证同样输出「换入结果未确认」
                $redis->command('del', ['sea:pool:1']);
                $redis->command('zAdd', ['sea:pool:1', 88888, $drift]);
                $tester = new CommandTester(new CanRebuildPoolCommand());
                $this->assertSame(Command::FAILURE, $tester->execute(['--sea' => '1']));
                $display = $tester->getDisplay();
                $this->assertStringContainsString('换入结果未确认', $display);
                $this->assertStringNotContainsString('旧池保留', $display);
            } finally {
                Context::set('redis.connections.default', null);
            }
        }
    }

    /**
     * 空海 DEL 判定矩阵：
     * 1) live 键不存在返回 0：服务与 CLI 均成功（文案写「已清理空海旧池」，不误报 PERSIST / 容量上限）；
     * 2) 真实 Redis 先执行 DEL（live 键已被删除）随后客户端丢失回复收到 false 或读异常：
     *    必须报「换入结果未确认」，绝不声称「旧池保留」；
     * 3) DEL 命令边界遇到 Redis 异常（如 ACL NOPERM 拒收），不再做消息文本或驱动猜测：
     *    统一归为结果未确认（PoolSwapUncertainException），真实 Redis 旧池原样未动、恢复权限后可重跑。
     */
    public function testRebuildEmptySeaDistinguishesZeroFromFalseDel(): void
    {
        $this->makeSea(3);
        $redis = IdentityTestApp::redis();
        HttpKernel::boot();

        // 1) live 键本不存在时 DEL 返回 0：空海重建正常成功
        $redis->command('del', ['sea:pool:3']);
        $this->assertSame(0, $this->pool->rebuildSea(3));
        $tester = new CommandTester(new CanRebuildPoolCommand());
        $this->assertSame(Command::SUCCESS, $tester->execute(['--sea' => '3']));
        $emptyDisplay = $tester->getDisplay();
        $this->assertStringContainsString('已清理空海旧池', $emptyDisplay);
        $this->assertStringNotContainsString('PERSIST', $emptyDisplay);
        $this->assertStringNotContainsString('容量上限内', $emptyDisplay);

        // 2) 真实执行 DEL 后客户端丢失回复（false 与 read error）：live 已消失，必须报结果未确认
        $real = \support\Redis::instance()->connection('default');
        foreach (['return_false', 'throw_read_error'] as $mode) {
            $stale = UuidV7::generate();
            $redis->command('zAdd', ['sea:pool:3', 88888, $stale]);

            $decorated = new class($real, $mode) extends PhpRedisConnection {
                public function __construct($real, private readonly string $mode)
                {
                    parent::__construct($real->client());
                }

                public function command($method, array $parameters = [])
                {
                    $result = parent::command($method, $parameters);
                    if (strtolower($method) === 'del' && ($parameters[0] ?? null) === 'sea:pool:3') {
                        // 真实 Redis 已删除 live 键；模拟客户端随后未收到回复
                        if ($this->mode === 'throw_read_error') {
                            throw new RedisException('read error on connection');
                        }

                        return false;
                    }

                    return $result;
                }
            };

            Context::set('redis.connections.default', $decorated);
            try {
                try {
                    $this->pool->rebuildSea(3);
                    $this->fail("模式 {$mode} 下空海 DEL 丢确认必须抛出换入结果未确认");
                } catch (PoolSwapUncertainException $e) {
                    $this->assertStringContainsString('换入结果未确认', $e->getMessage());
                    $this->assertStringNotContainsString('旧池保留', $e->getMessage());
                }
                $this->assertSame(0, (int) $redis->command('exists', ['sea:pool:3']), 'live 键已在真实 Redis 被删除');

                // 重建旧键并用 CLI 验收退出状态、输出与实际状态
                $redis->command('zAdd', ['sea:pool:3', 88888, $stale]);
                $tester = new CommandTester(new CanRebuildPoolCommand());
                $this->assertSame(Command::FAILURE, $tester->execute(['--sea' => '3']));
                $display = $tester->getDisplay();
                $this->assertStringContainsString('换入结果未确认', $display);
                $this->assertStringNotContainsString('旧池保留', $display);
                $this->assertSame(0, (int) $redis->command('exists', ['sea:pool:3']));
            } finally {
                Context::set('redis.connections.default', null);
            }
        }

        // 3) 空海 DEL 遇 RedisException（如 ACL NOPERM 拒收）：不分析驱动错误文本，边界统一归为换入结果未确认；
        //    live 未动，恢复权限后可重跑收敛
        $stale = UuidV7::generate();
        $redis->command('zAdd', ['sea:pool:3', 88888, $stale]);
        $admin = $redis->client();
        $noDelClient = null;
        try {
            $noDelClient = $this->createAclRedisClient(
                $admin,
                'fogport_empty_del_deny',
                'del-deny-pwd',
                ['~fogport:*', '+ping', '+select'],
            );
            $noDelConn = new PhpRedisConnection($noDelClient);

            Context::set('redis.connections.default', $noDelConn);
            try {
                try {
                    $this->pool->rebuildSea(3);
                    $this->fail('空海 DEL 抛 RedisException 必须归为换入结果未确认');
                } catch (PoolSwapUncertainException $e) {
                    $this->assertStringContainsString('换入结果未确认', $e->getMessage());
                    $this->assertStringNotContainsString('旧池保留', $e->getMessage());
                }
                $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:3', $stale]), 'NOPERM 下 Redis 旧池未被删除');

                $tester = new CommandTester(new CanRebuildPoolCommand());
                $this->assertSame(Command::FAILURE, $tester->execute(['--sea' => '3']));
                $this->assertStringContainsString('换入结果未确认', $tester->getDisplay());
                $this->assertStringNotContainsString('旧池保留', $tester->getDisplay());
                $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:3', $stale]));
            } finally {
                Context::set('redis.connections.default', null);
            }

            $this->assertSame(0, $this->pool->rebuildSea(3));
            $this->assertSame(0, (int) $redis->command('exists', ['sea:pool:3']), '恢复正常连接重跑后空海旧池被清除');
        } finally {
            try {
                $admin->rawCommand('ACL', 'DELUSER', 'fogport_empty_del_deny');
            } catch (Throwable) {
            }
            $noDelClient?->close();
        }
    }

    /**
     * 换入后修剪 zRemRangeByRank 返回 false（真实超限 keep_top=5 却有 6 条近期数据）：
     * 使用标准 CanPool（keep_top=5）与时钟控制使 6 条罐头均满足 resyncRecent 窗口，
     * 仅拦截 live 键的 zRemRangeByRank 返回 false（临时池两次修剪照常执行）；
     * 验证 CLI 退出 0、输出确认换入且不作「容量上限内」承诺、live zCard=6、TTL=-1、warning 存在。
     */
    public function testRebuildPostSwapPruneFalseLogsWarningAndKeepsSwappedPool(): void
    {
        $author = $this->makeCanUser();
        $ids = [];
        for ($i = 0; $i < 6; $i++) {
            $ids[] = $this->cans->createCan($author['id'], 1, "超限近期罐 $i", 'REAL', null)['id'];
        }
        $redis = IdentityTestApp::redis();
        $drift = UuidV7::generate();
        $redis->command('del', ['sea:pool:1']);
        $redis->command('zAdd', ['sea:pool:1', 88888, $drift]);

        HttpKernel::boot();
        $logs = InterceptLogs::default();
        $logs->reset();
        $real = \support\Redis::instance()->connection('default');
        $decorated = new class($real) extends PhpRedisConnection {
            public function __construct($real)
            {
                parent::__construct($real->client());
            }

            public function command($method, array $parameters = [])
            {
                if (strtolower($method) === 'zremrangebyrank' && ($parameters[0] ?? null) === 'sea:pool:1') {
                    return false;
                }

                return parent::command($method, $parameters);
            }
        };

        $container = Container::instance();
        $originalPool = $container->make(CanPool::class);
        // 绑定 keep_top=5 的标准 CanPool（无子类覆写），并用测试时钟使 6 条近期罐全部进入 resyncRecent
        $container->instance(CanPool::class, $this->pool);
        Context::set('redis.connections.default', $decorated);
        CarbonImmutable::setTestNow(CarbonImmutable::now('UTC')->subMinutes(1));
        try {
            $tester = new CommandTester(new CanRebuildPoolCommand());
            $this->assertSame(Command::SUCCESS, $tester->execute(['--sea' => '1']));
            $display = $tester->getDisplay();
            $this->assertStringContainsString('累积 6 罐头，池已原子换入', $display);
            $this->assertStringNotContainsString('容量上限内', $display, '修剪失败时不作容量上限承诺');

            $this->assertTrue($logs->hasWarningThatContains('can pool rebuild resync failed'), '换入后修剪 false 必须记 warning');
            $this->assertSame(6, (int) $redis->command('zCard', ['sea:pool:1']), 'keep_top=5 但修剪失败后实际池大小为 6');
            $this->assertSame(0, (int) $redis->command('zScore', ['sea:pool:1', $drift]), '旧漂移成员已被换掉');
            foreach ($ids as $id) {
                $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $id]), '6 条近期成员全部已在池中');
            }
            $this->assertSame(-1, (int) $redis->command('ttl', ['sea:pool:1']));

            // 服务层同场景断言：同样保留已换入池并记 warning，不抛异常
            $logs->reset();
            $this->assertSame(6, $this->pool->rebuildSea(1));
            $this->assertSame(6, (int) $redis->command('zCard', ['sea:pool:1']));
            $this->assertTrue($logs->hasWarningThatContains('can pool rebuild resync failed'));
        } finally {
            CarbonImmutable::setTestNow();
            Context::set('redis.connections.default', null);
            $container->instance(CanPool::class, $originalPool);
        }

        // 恢复正常修剪后重跑 CLI：最终修剪成功时收敛到 keep_top=5
        $container->instance(CanPool::class, $this->pool);
        try {
            $tester = new CommandTester(new CanRebuildPoolCommand());
            $this->assertSame(Command::SUCCESS, $tester->execute(['--sea' => '1']));
            $this->assertSame(5, (int) $redis->command('zCard', ['sea:pool:1']));
        } finally {
            $container->instance(CanPool::class, $originalPool);
        }
    }

    public function testConcurrentPicksClaimDistinctCansForSameUser(): void
    {
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $a = $this->cans->createCan($alice['id'], 1, '候选一', 'REAL', null)['id'];
        $b = $this->cans->createCan($alice['id'], 1, '候选二', 'REAL', null)['id'];

        $worker = __DIR__ . '/fixtures/pick-worker.php';
        $environment = getenv();
        $environment['CAN_WORKER_START_AT'] = sprintf('%.6F', microtime(true) + 1.2);
        $environment['CAN_WORKER_JOB'] = json_encode(['user_id' => $bob['id'], 'sea_id' => 1]);

        $processes = [];
        foreach ([0, 1] as $index) {
            $environment['CAN_WORKER_INDEX'] = (string) $index;
            $processes[] = [proc_open(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($worker), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 4), $environment), $pipes];
        }
        $results = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "工作进程异常退出：$stderr");
            $results[] = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        }

        $claimed = [];
        foreach ($results as $result) {
            $this->assertTrue($result['ok'], '并发捞取必须业务成功：' . json_encode($result));
            // 空结果不允许被丢弃：两个并发请求必须各自拿到非空且互异的合法候选，
            // 否则「都空也通过」会让去重回归失效
            $this->assertNotNull($result['item_id'], '并发双方都必须捞到候选：' . json_encode($result));
            $claimed[] = $result['item_id'];
        }
        $this->assertCount(count(array_unique($claimed)), $claimed, '同一用户的并发捞取绝不重复投递同一罐');
        $this->assertEqualsCanonicalizing([$a, $b], $claimed, '两个结果恰好是全部两个有效候选');
    }

    public function testPruneKeepsTopScoresAndRestoreRecoversRecentChanges(): void
    {
        $redis = IdentityTestApp::redis();
        // 投喂 8 个低分垃圾成员 + 1 个真实公开罐头（created+红利，远高于垃圾分）
        for ($i = 0; $i < 8; $i++) {
            $redis->command('zAdd', ['sea:pool:1', (float) $i, 'junk-' . $i]);
        }
        $alice = $this->makeCanUser();
        $kept = $this->cans->createCan($alice['id'], 1, '高分罐', 'REAL', null);

        // 恢复（窗口内 1 罐）之后修剪：保留最高 5 条
        $this->assertSame(1, $this->pool->pruneAndRestore(), '窗口内公开罐头被恢复');
        $this->assertSame(5, (int) $redis->command('zCard', ['sea:pool:1']), '修剪保留最高 5 条');
        $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $kept['id']]), '真实罐头在保留集合中');
        $this->assertSame(0, (int) $redis->command('zScore', ['sea:pool:1', 'junk-3']), '最低分的垃圾被修剪');

        // 「恢复后修剪」容量收敛：模拟漂移（新罐被移出池）后，恢复会重新入池（+1 超上限），
        // 随后的修剪必须把它压回 keep_top——恢复不会让池突破容量上限
        $fresh = $this->cans->createCan($alice['id'], 1, '更新罐', 'REAL', null);
        $redis->command('zRem', ['sea:pool:1', $fresh['id']]);
        $this->pool->pruneAndRestore();
        $this->assertSame(5, (int) $redis->command('zCard', ['sea:pool:1']), '恢复后修剪收敛回容量上限');
        $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $fresh['id']]), '恢复的新罐在池中');
        $this->assertSame(0, (int) $redis->command('zScore', ['sea:pool:1', 'junk-4']), '被挤出的是最低分成员');
    }

    public function testRestoreSkipsChangesOutsideWindow(): void
    {
        $redis = IdentityTestApp::redis();
        $alice = $this->makeCanUser();
        $old = $this->cans->createCan($alice['id'], 1, '窗口外罐头', 'REAL', null);
        DB::table('cans')->where('id', $old['id'])->update(['updated_at' => '2026-01-01 00:00:00+00']);
        $redis->command('del', ['sea:pool:1']);

        $this->pool->pruneAndRestore();

        $this->assertSame(0, (int) $redis->command('zScore', ['sea:pool:1', $old['id']]), '窗口外变更不恢复');
    }

    /** 短批认领后候选在 PG 失效时，不因 poolEndedHere 直接返回 null，而是继续尝试同批剩余候选 */
    public function testPickRetriesRemainingCandidatesInShortBatchWhenClaimedCanBecomesInvalid(): void
    {
        $author = $this->makeCanUser();
        $reader = $this->makeCanUser();
        $invalidated = $this->cans->createCan($author['id'], 1, '认领瞬间失效的罐', 'REAL', null)['id'];
        $fallback = $this->cans->createCan($author['id'], 1, '同批剩余合法罐', 'REAL', null)['id'];
        $redis = IdentityTestApp::redis();

        $state = new ArrayObject(['calls' => 0]);
        $pool = new readonly class($this->facade, Container::get(SafetyFacadeInterface::class), 3, 3, 604800, 5, 120, $invalidated, $state) extends CanPool {
            public function __construct(
                IdentityFacadeInterface $identity,
                SafetyFacadeInterface $safety,
                int $candidateBatch,
                int $candidateBatches,
                int $seenTtlSeconds,
                int $keepTop,
                int $restoreWindowMinutes,
                private string $invalidatedId,
                private ArrayObject $state,
            ) {
                parent::__construct($identity, $safety, $candidateBatch, $candidateBatches, $seenTtlSeconds, $keepTop, $restoreWindowMinutes);
            }

            protected function claimCandidates($redis, string $seenKey, array $candidates): string
            {
                $this->state['calls'] = $this->state['calls'] + 1;
                if ($this->state['calls'] === 1) {
                    $claimed = parent::claimCandidates($redis, $seenKey, [$this->invalidatedId]);
                    // 模拟批复核与认领重读之间的并发隐藏
                    DB::table('cans')->where('id', $this->invalidatedId)->update(['visibility' => Can::VISIBILITY_PRIVATE]);

                    return $claimed;
                }

                return parent::claimCandidates($redis, $seenKey, $candidates);
            }
        };

        $picked = $pool->pick($reader['id'], 1);

        $this->assertNotNull($picked, '短批内首个候选失效后必须继续尝试该批剩余候选');
        $this->assertSame($fallback, $picked['id']);
        $this->assertSame(2, $state['calls']);
        $seen = (array) $redis->command('sMembers', [CanPool::seenKey($reader['id'])]);
        $this->assertEqualsCanonicalizing([$invalidated, $fallback], array_values($seen), '保留已认领的 seen 语义');
    }

    /** 批过滤后、认领重读前出现双向拉黑竞态：不投递被拉黑候选、不删公共池，并继续尝试同批剩余候选 */
    public function testPickRetriesRemainingCandidatesAndKeepsPublicPoolWhenMutualBlockRacesAfterBatchFilter(): void
    {
        $authorA = $this->makeCanUser();
        $authorB = $this->makeCanUser();
        $reader = $this->makeCanUser();
        $otherReader = $this->makeCanUser();
        $blockedCan = $this->cans->createCan($authorA['id'], 1, '竞态拉黑作者的罐', 'REAL', null)['id'];
        $goodCan = $this->cans->createCan($authorB['id'], 1, '同批未拉黑作者的罐', 'REAL', null)['id'];
        $redis = IdentityTestApp::redis();

        $state = new ArrayObject(['calls' => 0]);
        $blocks = $this->blocks;
        $pool = new readonly class($this->facade, Container::get(SafetyFacadeInterface::class), 3, 3, 604800, 5, 120, $blockedCan, $authorA['id'], $reader['id'], $blocks, $state) extends CanPool {
            public function __construct(
                IdentityFacadeInterface $identity,
                SafetyFacadeInterface $safety,
                int $candidateBatch,
                int $candidateBatches,
                int $seenTtlSeconds,
                int $keepTop,
                int $restoreWindowMinutes,
                private string $blockedCanId,
                private string $authorAId,
                private string $readerId,
                private \app\Modules\Safety\Service\BlockService $blocks,
                private ArrayObject $state,
            ) {
                parent::__construct($identity, $safety, $candidateBatch, $candidateBatches, $seenTtlSeconds, $keepTop, $restoreWindowMinutes);
            }

            protected function claimCandidates($redis, string $seenKey, array $candidates): string
            {
                $this->state['calls'] = $this->state['calls'] + 1;
                if ($this->state['calls'] === 1) {
                    $claimed = parent::claimCandidates($redis, $seenKey, [$this->blockedCanId]);
                    // 模拟在批复核通过后、认领后重读之前，作者对拉黑发起人建立拉黑关系
                    $this->blocks->blockUsersInternal($this->authorAId, $this->readerId, 'CAN', '一条罐头');

                    return $claimed;
                }

                return parent::claimCandidates($redis, $seenKey, $candidates);
            }
        };

        $picked = $pool->pick($reader['id'], 1);

        $this->assertNotNull($picked, '双向拉黑竞态命中的候选应跳过并继续尝试同批剩余候选');
        $this->assertSame($goodCan, $picked['id']);
        $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $blockedCan]), '不得因单用户拉黑删除公共候选池成员');

        // 未被拉黑的其他用户仍可捞到该公共候选
        $otherPickedIds = [];
        while (($item = $this->pool->pick($otherReader['id'], 1)) !== null) {
            $otherPickedIds[] = $item['id'];
        }
        $this->assertContains($blockedCan, $otherPickedIds);
    }

    /** 逐海先恢复再修剪且按海隔离失败；Crontab 按汇总区分成功 / 部分失败 / 失败，日志仅记海 ID、阶段与脱敏异常类别 */
    public function testPruneAndRestoreIsolatesSeaFailuresAndCrontabSummarizesOutcomes(): void
    {
        $author = $this->makeCanUser();
        $redis = IdentityTestApp::redis();
        for ($i = 0; $i < 8; $i++) {
            $redis->command('zAdd', ['sea:pool:1', (float) $i, 'junk-1-' . $i]);
            $redis->command('zAdd', ['sea:pool:2', (float) $i, 'junk-2-' . $i]);
        }
        $recent1 = $this->cans->createCan($author['id'], 1, '海1近期罐', 'REAL', null)['id'];
        $recent2 = $this->cans->createCan($author['id'], 2, '海2近期罐', 'REAL', null)['id'];
        $redis->command('zRem', ['sea:pool:1', $recent1]);
        $redis->command('zRem', ['sea:pool:2', $recent2]);

        HttpKernel::boot();
        $logs = InterceptLogs::default();
        $real = \support\Redis::instance()->connection('default');
        $container = Container::instance();
        $originalPool = $container->make(CanPool::class);

        try {
            // 1) 部分失败：sea 1 在 prune 阶段返回 false，sea 2 仍照常先恢复后修剪至 keepTop=5
            $logs->reset();
            $container->instance(CanPool::class, $this->pool);
            $partialRedis = new class($real) extends PhpRedisConnection {
                public function __construct($real)
                {
                    parent::__construct($real->client());
                }

                public function command($method, array $parameters = [])
                {
                    if (strtolower($method) === 'zremrangebyrank' && ($parameters[0] ?? null) === 'sea:pool:1') {
                        return false;
                    }

                    return parent::command($method, $parameters);
                }
            };
            Context::set('redis.connections.default', $partialRedis);
            try {
                $summary = Crontab::runCanPoolMaintenance();
            } finally {
                Context::set('redis.connections.default', null);
            }
            $this->assertSame('partial_failure', $summary['status']);
            $this->assertSame(2, $summary['total_seas']);
            $this->assertSame(1, $summary['succeeded']);
            $this->assertSame(1, $summary['failed']);
            $this->assertSame([['sea_id' => 1, 'stage' => 'prune', 'exception' => RuntimeException::class]], $summary['failures']);
            $this->assertSame(5, (int) $redis->command('zCard', ['sea:pool:2']), 'sea 1 失败不得阻断 sea 2 修剪');
            $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:2', $recent2]), 'sea 2 近期罐已恢复');
            $this->assertTrue($logs->hasWarningThatContains('can pool maintenance partially failed'));
            $this->assertFalse($logs->hasWarningThatContains('can pool sea maintenance failed'), 'failures 已含海与阶段诊断，不再重复逐海写同一失败日志');
            $partialRecords = $logs->getRecords();
            $this->assertCount(1, $partialRecords);
            $partialPayload = is_object($partialRecords[0]) && method_exists($partialRecords[0], 'toArray') ? $partialRecords[0]->toArray() : $partialRecords[0];
            $this->assertSame([['sea_id' => 1, 'stage' => 'prune', 'exception' => RuntimeException::class]], $partialPayload['context']['failures']);

            // 2) 全失败：sea 1 在 restore 抛带敏感字异常，sea 2 在 prune 返回 false；日志不泄露异常原文
            $logs->reset();
            $failPool = new readonly class($this->facade, Container::get(SafetyFacadeInterface::class), 200, 3, 604800, 5, 120) extends CanPool {
                protected function resyncRecent(int $seaId, CarbonImmutable $since): int
                {
                    if ($seaId === 1) {
                        throw new RuntimeException('secret-dsn-pg-host-leak');
                    }

                    return parent::resyncRecent($seaId, $since);
                }
            };
            $container->instance(CanPool::class, $failPool);
            $pruneFailSea2 = new class($real) extends PhpRedisConnection {
                public function __construct($real)
                {
                    parent::__construct($real->client());
                }

                public function command($method, array $parameters = [])
                {
                    if (strtolower($method) === 'zremrangebyrank' && ($parameters[0] ?? null) === 'sea:pool:2') {
                        return false;
                    }

                    return parent::command($method, $parameters);
                }
            };
            Context::set('redis.connections.default', $pruneFailSea2);
            try {
                $summary = Crontab::runCanPoolMaintenance();
            } finally {
                Context::set('redis.connections.default', null);
            }
            $this->assertSame('failed', $summary['status']);
            $this->assertSame(0, $summary['succeeded']);
            $this->assertSame(2, $summary['failed']);
            $this->assertSame([
                ['sea_id' => 1, 'stage' => 'restore', 'exception' => RuntimeException::class],
                ['sea_id' => 2, 'stage' => 'prune', 'exception' => RuntimeException::class],
            ], $summary['failures']);
            $this->assertTrue($logs->hasErrorThatContains('can pool maintenance failed'));
            $this->assertFalse($logs->hasWarningThatContains('can pool sea maintenance failed'), '全失败汇总不再与 per-sea 重复记日志');
            $this->assertCount(1, $logs->getRecords());
            foreach ($logs->getRecords() as $record) {
                $payload = is_object($record) && method_exists($record, 'toArray') ? $record->toArray() : $record;
                $this->assertSame([
                    ['sea_id' => 1, 'stage' => 'restore', 'exception' => RuntimeException::class],
                    ['sea_id' => 2, 'stage' => 'prune', 'exception' => RuntimeException::class],
                ], $payload['context']['failures']);
                $this->assertStringNotContainsString('secret-dsn-pg-host-leak', json_encode($payload, JSON_UNESCAPED_UNICODE));
            }

            // 3) 成功：两海均完成恢复并修剪到 keepTop=5
            $logs->reset();
            $container->instance(CanPool::class, $this->pool);
            $summary = Crontab::runCanPoolMaintenance();
            $this->assertSame('success', $summary['status']);
            $this->assertSame(2, $summary['succeeded']);
            $this->assertSame(0, $summary['failed']);
            $this->assertSame(5, (int) $redis->command('zCard', ['sea:pool:1']));
            $this->assertSame(5, (int) $redis->command('zCard', ['sea:pool:2']));
            $this->assertTrue($logs->hasInfoThatContains('can pool maintenance completed'));
        } finally {
            $container->instance(CanPool::class, $originalPool);
        }
    }

    /** 超出默认 120 分钟恢复窗口且候选池丢失时，pruneAndRestore 不恢复，必须通过 can:rebuild-pool --sea=ID 重跑 */
    public function testRebuildRecoversChangesOutsideRestoreWindow(): void
    {
        $author = $this->makeCanUser();
        $reader = $this->makeCanUser();
        $oldCanId = $this->cans->createCan($author['id'], 1, '超窗历史公开罐', 'REAL', null)['id'];
        DB::table('cans')->where('id', $oldCanId)->update([
            'updated_at' => CarbonImmutable::now('UTC')->subMinutes(180)->format('Y-m-d H:i:sP'),
        ]);
        $redis = IdentityTestApp::redis();
        $redis->command('del', ['sea:pool:1']);

        // 120 分钟恢复窗口不会恢复超窗变更
        $this->assertSame(0, $this->pool->pruneAndRestore());
        $this->assertSame(0, (int) $redis->command('zScore', ['sea:pool:1', $oldCanId]));

        HttpKernel::boot();
        $tester = new CommandTester(new CanRebuildPoolCommand());
        $this->assertSame(Command::SUCCESS, $tester->execute(['--sea' => '1']));
        $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $oldCanId]), '重建命令恢复超窗历史罐头');
        $this->assertSame(-1, (int) $redis->command('ttl', ['sea:pool:1']));
        $picked = $this->pool->pick($reader['id'], 1);
        $this->assertSame($oldCanId, $picked['id'] ?? null);
    }

    public function testRebuildSeaIsIdempotentAndPgAuthoritative(): void
    {
        $alice = $this->makeCanUser();
        $public = $this->cans->createCan($alice['id'], 1, '公开', 'REAL', null)['id'];
        $private = $this->cans->createCan($alice['id'], 1, '私有', 'REAL', null, 'PRIVATE')['id'];
        $deleted = $this->cans->createCan($alice['id'], 1, '将删', 'REAL', null)['id'];
        $this->cans->deleteCan($alice['id'], $deleted);
        $redis = IdentityTestApp::redis();
        // 预埋漂移成员（不存在于 PG）
        $redis->command('zAdd', ['sea:pool:1', 99999, UuidV7::generate()]);

        $count = $this->pool->rebuildSea(1);
        $this->assertSame(1, $count, '只有公开罐头入池');
        $this->assertSame(1, (int) $redis->command('zCard', ['sea:pool:1']), '临时键整体换入覆盖旧成员');
        $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $public]));
        $this->assertSame(0, (int) $redis->command('zScore', ['sea:pool:1', $private]));
        // Redis *STORE 清除目标 TTL：即使旧 live 带 TTL，换入后正式池永久存在（TTL = -1）
        $this->assertSame(-1, (int) $redis->command('ttl', ['sea:pool:1']), '换入后 live 池不得携带 TTL');

        // 重跑幂等
        $this->assertSame(1, $this->pool->rebuildSea(1));
        $this->assertSame(1, (int) $redis->command('zCard', ['sea:pool:1']));
        $this->assertSame(-1, (int) $redis->command('ttl', ['sea:pool:1']));
        $this->assertSame([], (array) $redis->command('keys', ['sea:pool:1:rebuild:*']), '临时键不残留');
    }

    public function testRebuildCapsPoolAtKeepTop(): void
    {
        $alice = $this->makeCanUser();
        $facade = $this->facade;
        $safety = Container::get(SafetyFacadeInterface::class);
        $ids = [];
        for ($i = 0; $i < 7; $i++) {
            $ids[] = $this->cans->createCan($alice['id'], 2, "罐 $i", 'REAL', null)['id'];
        }
        $redis = IdentityTestApp::redis();

        // 采样构建期临时池峰值：批间修剪应使峰值受控（chunk=2，无批剪时 7 罐会涨到 7）
        $state = new ArrayObject(['max' => 0]);
        $pool = new readonly class($facade, $safety, 200, 3, 604800, 5, 120, $state) extends CanPool {
            public function __construct(
                IdentityFacadeInterface $identity,
                SafetyFacadeInterface $safety,
                int $candidateBatch,
                int $candidateBatches,
                int $seenTtlSeconds,
                int $keepTop,
                int $restoreWindowMinutes,
                private ArrayObject $state,
            ) {
                parent::__construct($identity, $safety, $candidateBatch, $candidateBatches, $seenTtlSeconds, $keepTop, $restoreWindowMinutes);
            }

            protected function writeTempChunk(string $temp, iterable $cans): void
            {
                parent::writeTempChunk($temp, $cans);
                $size = (int) IdentityTestApp::redis()->command('zCard', [$temp]);
                if ($size > $this->state['max']) {
                    $this->state->offsetSet('max', $size);
                }
            }
        };

        $count = $pool->rebuildSea(2, 2);

        $this->assertSame(7, $count, '返回值为累积扫描数');
        $this->assertSame(5, (int) $redis->command('zCard', ['sea:pool:2']), '重建同样受 keep_top 容量约束');
        $this->assertSame(-1, (int) $redis->command('ttl', ['sea:pool:2']), '换入后 live 池无 TTL');
        $this->assertLessThanOrEqual(6, $state['max'], '临时池按批修剪：构建期峰值 ≤ keep_top + 批大小（无批剪会到 7）');
        // created 升序 + 同红利 → 分数从新到旧递减：保留的是最新 5 罐，最旧 2 罐被修剪
        foreach (array_slice($ids, 2) as $newestId) {
            $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:2', $newestId]));
        }
        $this->assertSame(0, (int) $redis->command('zScore', ['sea:pool:2', $ids[0]]), '最旧罐头被容量修剪');
        $this->assertSame(0, (int) $redis->command('zScore', ['sea:pool:2', $ids[1]]));
    }

    /** 空海重建：清掉残留旧池后，重建期间的并发发布也走 resync 补回，live 池 PERSIST 永久化 */
    public function testRebuildEmptySeaResyncsConcurrentPublish(): void
    {
        $this->makeSea(3);
        $alice = $this->makeCanUser();
        $facade = $this->facade;
        $safety = Container::get(SafetyFacadeInterface::class);
        $redis = IdentityTestApp::redis();
        // 空海残留旧池（全部成员已非公开的历史现场）
        $stale = UuidV7::generate();
        $redis->command('zAdd', ['sea:pool:3', 88888, $stale]);

        $state = new ArrayObject(['service' => $this->cans, 'author' => $alice['id'], 'fired' => false, 'new_can' => null]);
        $pool = new readonly class($facade, $safety, 200, 3, 604800, 5, 120, $state) extends CanPool {
            public function __construct(
                IdentityFacadeInterface $identity,
                SafetyFacadeInterface $safety,
                int $candidateBatch,
                int $candidateBatches,
                int $seenTtlSeconds,
                int $keepTop,
                int $restoreWindowMinutes,
                private ArrayObject $state,
            ) {
                parent::__construct($identity, $safety, $candidateBatch, $candidateBatches, $seenTtlSeconds, $keepTop, $restoreWindowMinutes);
            }

            protected function resyncRecent(int $seaId, CarbonImmutable $since): int
            {
                if (!$this->state['fired']) {
                    $this->state->offsetSet('fired', true);
                    // 模拟重建期间（扫描结果为空之后）的并发发布
                    $this->state->offsetSet('new_can', $this->state['service']->createCan($this->state['author'], 3, '空海重建期间发布', 'REAL', null)['id']);
                }

                return parent::resyncRecent($seaId, $since);
            }
        };

        $count = $pool->rebuildSea(3);

        $this->assertSame(0, $count, '空海累积 0 罐');
        $this->assertSame(0, (int) $redis->command('zScore', ['sea:pool:3', $stale]), '旧池残留被清掉');
        $this->assertTrue($state['fired']);
        $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:3', (string) $state['new_can']]), '重建期间的并发发布被 resync 补回');
        $this->assertSame(-1, (int) $redis->command('ttl', ['sea:pool:3']), 'resync 后 live 池同样无 TTL');
    }

    public function testRebuildFailureKeepsLivePoolIntact(): void
    {
        $alice = $this->makeCanUser();
        $facade = $this->facade;
        $safety = Container::get(SafetyFacadeInterface::class);
        $existing = $this->cans->createCan($alice['id'], 1, '既有罐', 'REAL', null)['id'];
        $redis = IdentityTestApp::redis();
        // live 池的既有内容（含一条漂移成员）：失败后必须原样保留
        $drift = UuidV7::generate();
        $redis->command('zAdd', ['sea:pool:1', 88888, $drift]);

        // 故障注入：重建写入临时键的第一步即抛异常
        $pool = new readonly class($facade, $safety, 200, 3, 604800, 5, 120) extends CanPool {
            protected function writeTempChunk(string $temp, iterable $cans): void
            {
                throw new RuntimeException('注入的重建故障');
            }
        };

        try {
            $pool->rebuildSea(1);
            $this->fail('注入故障必须使 rebuildSea 抛出');
        } catch (RuntimeException $e) {
            $this->assertSame('注入的重建故障', $e->getMessage());
        }

        // live 键原样保留（既有成员 + 漂移成员），临时键已被清理
        $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $existing]), '失败后既有成员保留');
        $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $drift]), '失败后 live 池不被破坏');
        $this->assertSame([], (array) $redis->command('keys', ['sea:pool:1:rebuild:*']), '临时键已被清理（另有 TTL 兜底）');

        // 故障后重跑正常重建成功
        $this->assertSame(1, $this->pool->rebuildSea(1));
        $this->assertSame(1, (int) $redis->command('zCard', ['sea:pool:1']));
    }

    public function testRebuildConvergesConcurrentWritesAfterSwap(): void
    {
        $alice = $this->makeCanUser();
        $facade = $this->facade;
        $safety = Container::get(SafetyFacadeInterface::class);
        // 可变状态盒（readonly 匿名类的可变注入点）：首笔临时写入时模拟一次并发发布
        $state = new ArrayObject(['service' => $this->cans, 'author' => $alice['id'], 'fired' => false, 'new_can' => null]);
        $pool = new readonly class($facade, $safety, 200, 3, 604800, 5, 120, $state) extends CanPool {
            public function __construct(
                IdentityFacadeInterface $identity,
                SafetyFacadeInterface $safety,
                int $candidateBatch,
                int $candidateBatches,
                int $seenTtlSeconds,
                int $keepTop,
                int $restoreWindowMinutes,
                private ArrayObject $state,
            ) {
                parent::__construct($identity, $safety, $candidateBatch, $candidateBatches, $seenTtlSeconds, $keepTop, $restoreWindowMinutes);
            }

            protected function writeTempChunk(string $temp, iterable $cans): void
            {
                if (!$this->state['fired']) {
                    $this->state->offsetSet('fired', true);
                    // 模拟重建期间的并发发布：afterCommit 投影写的是 live 键，随后会被 ZUNIONSTORE 覆盖
                    $this->state->offsetSet('new_can', $this->state['service']->createCan($this->state['author'], 1, '重建期间新罐', 'REAL', null)['id']);
                }
                parent::writeTempChunk($temp, $cans);
            }
        };

        $existing = $this->cans->createCan($alice['id'], 1, '既有罐', 'REAL', null)['id'];
        $redis = IdentityTestApp::redis();

        $count = $pool->rebuildSea(1);

        $this->assertSame(1, $count, '并发罐晚于扫描批次，不计入累积数');
        $this->assertTrue($state['fired']);
        // 收敛：ZUNIONSTORE 覆盖掉的并发投影被「换入后按重建起点恢复近期变更」补回
        $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $existing]), '既有成员随临时键换入');
        $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', (string) $state['new_can']]), '重建期间并发发布的罐头被收敛补回');
        $this->assertSame(2, (int) $redis->command('zCard', ['sea:pool:1']));
        $this->assertSame(-1, (int) $redis->command('ttl', ['sea:pool:1']), '换入后 live 池无 TTL');
    }

    public function testShadowHideRemovesCanFromPoolViaListener(): void
    {
        $alice = $this->makeCanUser();
        $reporter = $this->makeCanUser(trustScore: 100);
        $canId = $this->cans->createCan($alice['id'], 1, '将被暗隐藏', 'REAL', null)['id'];
        $redis = IdentityTestApp::redis();
        $this->assertGreaterThan(0, (float) $redis->command('zScore', ['sea:pool:1', $canId]));

        // 真实举报达阈值 → 处置 PUBLIC→SHADOW_HIDDEN → 提交后事件 → 监听器移出池
        $result = $this->reports->submit($reporter['id'], 'CAN', $canId, 'YP');
        $this->assertSame(2, $result['status']);
        $this->assertSame(0, (int) $redis->command('zScore', ['sea:pool:1', $canId]), '暗隐藏罐头提交后移出捞罐池');
    }

    public function testPickHttpBoundaries(): void
    {
        $alice = $this->makeCanUser();
        $kernel = $this->kernel();

        // 未登录 401；严格入参；海不存在 404
        $this->assertSame(401, $kernel->request('POST', '/v1/cans/pick', ['json' => ['sea_id' => 1]])->status());
        foreach ([['content' => 'x'], ['sea_id' => '1'], ['sea_id' => 1.5], ['sea_id' => 0]] as $payload) {
            $response = $kernel->request('POST', '/v1/cans/pick', ['token' => $alice['token'], 'json' => $payload]);
            $this->assertSame(400, $response->status(), json_encode($payload));
            $this->assertSame(ErrorCode::INVALID_PARAM, $response->json()['code']);
        }
        $response = $kernel->request('POST', '/v1/cans/pick', ['token' => $alice['token'], 'json' => ['sea_id' => 999]]);
        $this->assertSame(404, $response->status());

        // 空池：200 {item: null}
        $response = $kernel->request('POST', '/v1/cans/pick', ['token' => $alice['token'], 'json' => ['sea_id' => 1]]);
        $this->assertSame(200, $response->status(), $response->rawBody());
        $this->assertNull($response->json()['data']['item']);
    }

    public function testPickHttpReturnsWhitelistedViewAndIsRateLimited(): void
    {
        $alice = $this->makeCanUser();
        $bob = $this->makeCanUser();
        $bobOwn = $this->cans->createCan($bob['id'], 1, 'bob 自己的罐', 'REAL', null);
        $canId = $this->cans->createCan($alice['id'], 1, '可捞的罐', 'REAL', null)['id'];
        $redis = IdentityTestApp::redis();
        $redis->command('zRem', ['sea:pool:1', $bobOwn['id']]);

        $response = $this->kernel()->request('POST', '/v1/cans/pick', ['token' => $bob['token'], 'remoteIp' => '198.18.99.7', 'json' => ['sea_id' => 1]]);
        $this->assertSame(200, $response->status(), $response->rawBody());
        $item = $response->json()['data']['item'];
        $this->assertSame($canId, $item['id'], 'bob 自己的罐不会被捞给自己');
        $this->assertSame(
            ['id', 'sea_id', 'content', 'visibility', 'allow_comment', 'reply_count', 'like_count', 'created_at', 'author', 'liked_by_me'],
            array_keys($item),
        );

        // 限流 30/min：pick 场景按用户计数（清掉已捞集合与限流桶，重复从干净状态起算）
        $limit = (int) config('can.rate_limit.pick.limit');
        $this->assertSame(30, $limit);
        $redis->command('del', ['user:seen:' . $bob['id'], 'rl:sliding:can:pick:user:' . $bob['id']]);
        for ($i = 0; $i < $limit; $i++) {
            $this->kernel()->request('POST', '/v1/cans/pick', ['token' => $bob['token'], 'remoteIp' => '198.18.99.7', 'json' => ['sea_id' => 1]]);
        }
        $response = $this->kernel()->request('POST', '/v1/cans/pick', ['token' => $bob['token'], 'remoteIp' => '198.18.99.7', 'json' => ['sea_id' => 1]]);
        $this->assertSame(429, $response->status());
        $this->assertSame(ErrorCode::RATE_LIMITED, $response->json()['code']);
    }

    /**
     * 创建并连接带指定 Redis ACL 规则的独立客户端，按 CONNECT -> AUTH -> SELECT -> OPT_PREFIX 顺序对齐测试配置。
     *
     * @param list<string> $rules
     */
    private function createAclRedisClient(\Redis $admin, string $username, string $password, array $rules): \Redis
    {
        $config = IdentityTestApp::redisConfig();
        $this->assertIsArray($config, '必须配置 IDENTITY_TEST_REDIS_* 才能建立测试 ACL 连接');

        $this->assertTrue(
            $admin->rawCommand('ACL', 'SETUSER', $username, 'on', '>' . $password, ...$rules),
            "ACL SETUSER 必须成功：$username",
        );

        $client = new \Redis();
        try {
            $this->assertTrue(
                $client->connect((string) $config['host'], (int) ($config['port'] ?? 6379)),
                "Redis CONNECT 必须成功：$username",
            );
            $this->assertTrue(
                $client->rawCommand('AUTH', $username, $password),
                "Redis AUTH 必须成功：$username",
            );
            $this->assertTrue(
                $client->rawCommand('SELECT', (int) ($config['database'] ?? 0)),
                "Redis SELECT 必须成功：$username",
            );

            $prefix = (string) ($config['options']['prefix'] ?? '');
            if ($prefix !== '') {
                $this->assertTrue(
                    $client->setOption(\Redis::OPT_PREFIX, $prefix),
                    "Redis OPT_PREFIX 设置必须成功：$username",
                );
            }
        } catch (Throwable $e) {
            try {
                $client->close();
            } catch (Throwable) {
            }
            throw $e;
        }

        return $client;
    }
}
