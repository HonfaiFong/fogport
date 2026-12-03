<?php

declare(strict_types=1);

namespace app\Modules\Safety\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Safety\Model\UserBlock;
use app\Modules\Safety\Presenter\BlockPresenter;
use app\support\DbLock;
use app\support\KeysetCursor;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use JsonException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Throwable;
use Webman\Event\Event;

/**
 * 穿透马甲拉黑：写入、列表、解除、注销清理与双向判定。
 *
 * 并发约定：同一真实用户对的拉黑写入与解除拉黑，和 Chat 的建聊 / 发送 / 亮相 / 已读
 * 共用一把 PG 事务咨询锁（lockUserPair，键为排序后的用户对，与载体 pair_key 域区分），
 * 在 DB::transaction() 事务体开头获取，事务提交或回滚时自动释放；重复拉黑靠复合主键
 * 唯一约束兜底 409。事件一律 DB::afterCommit()；事务内禁止任何 Redis I/O。
 * 判定直查 PostgreSQL（PostgreSQL 的 UUID 比较不区分大小写，入参一律先小写归一化，
 * 保证大写形式访问与全小写等价）：无缓存层，读写同源，不存在缓存一致性问题。
 * 本服务无状态（不持连接），容器装配 singleton。
 */
final readonly class BlockService
{
    public function __construct(private TargetRegistry $registry)
    {
    }

    /**
     * 穿透马甲拉黑：解析目标 → 禁自拉黑 → 幂等写入 → 提交后广播事件。
     *
     * @return array BlockPresenter 白名单视图
     * @throws BusinessException 载体无效 400 / 目标不存在 404 / 自拉黑 30003 / 重复拉黑 30002
     */
    public function blockByTarget(string $actorUserId, string $targetType, string $targetId): array
    {
        // 载体 ID 归一化为小写：解析器拿到的小写串与举报、机审链路一致
        $resolved = $this->registry->resolve($targetType, strtolower($targetId), $actorUserId);
        if ($resolved->targetUserId === $actorUserId) {
            throw new BusinessException(ErrorCode::CANNOT_BLOCK_SELF, '不能拉黑自己', 400);
        }

        return $this->blockUsersInternal($actorUserId, $resolved->targetUserId, $resolved->sourceType, $resolved->displayLabel);
    }

    /** 直接写入一条拉黑关系（内部写入与测试入口）。载体解析语义由调用方负责。 */
    public function blockUsersInternal(string $blockerUserId, string $blockedUserId, string $sourceType, string $displayLabel): array
    {
        $blockerUserId = strtolower($blockerUserId);
        $blockedUserId = strtolower($blockedUserId);
        if ($blockerUserId === $blockedUserId) {
            throw new BusinessException(ErrorCode::CANNOT_BLOCK_SELF, '不能拉黑自己', 400);
        }

        try {
            /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
            $block = DB::transaction(function () use ($blockerUserId, $blockedUserId, $sourceType, $displayLabel): UserBlock {
                // 与 Chat 建聊 / 发送共用同一把用户对咨询锁，串行拉黑与会话写路径（提交或回滚自动释放）
                self::lockUserPair($blockerUserId, $blockedUserId);
                $id = UuidV7::generate();
                $block = UserBlock::query()->create([
                    'id' => $id,
                    'blocker_user_id' => $blockerUserId,
                    'blocked_user_id' => $blockedUserId,
                    'source_context' => [
                        'source_type' => $sourceType,
                        'display_label' => $displayLabel,
                    ],
                    'created_at' => CarbonImmutable::now(),
                ]);

                DB::afterCommit(function () use ($blockerUserId, $blockedUserId, $id): void {
                    Event::emit('safety.user_blocked', [
                        'blocker_user_id' => $blockerUserId,
                        'blocked_user_id' => $blockedUserId,
                        'block_id' => $id,
                    ]);
                });

                return $block;
            });
        } catch (UniqueConstraintViolationException) {
            throw new BusinessException(ErrorCode::ALREADY_BLOCKED, '', 409);
        }

        return BlockPresenter::render($block);
    }

    /**
     * 同一真实用户对的 PG 事务咨询锁：Chat 与 Safety 共用的锁协议入口。
     * 键为排序后的用户对（小写），与拉黑 / 会话的载体 pair_key 来源域区分。
     * 必须在 DB::transaction() 事务体内调用，随事务结束自动释放。
     */
    public function lockUserPair(string $userA, string $userB): void
    {
        [$min, $max] = self::orderedPair($userA, $userB);
        DbLock::advisoryXactLock("user-pair:$min|$max");
    }

    /**
     * 拉黑列表：游标分页（keyset，按 created_at DESC + id DESC），默认 20、最大 50。
     *
     * @return array{items: list<array>, next_cursor: ?string}
     *
     * @throws BusinessException 游标非法时 400
     * @throws JsonException 游标编码失败（理论不可达，created_at 恒为合法时间）
     */
    public function listForUser(string $userId, int $limit = 20, ?string $cursor = null): array
    {
        $limit = min(max($limit, 1), 50);
        $query = UserBlock::query()->scopes(['blockedBy' => [$userId]]);
        if ($cursor !== null) {
            // Safety /blocks 维持既有游标合约（t/id，无域绑定），KeysetCursor 兼容解析历史游标
            [$since, $sinceId] = KeysetCursor::decode($cursor);
            $query->where(static function ($q) use ($since, $sinceId): void {
                $q->where('created_at', '<', $since)
                    ->orWhere(static fn ($inner) => $inner->where('created_at', $since)->where('id', '<', $sinceId));
            });
        }

        /** @var Collection<int, UserBlock> $blocks */
        $blocks = $query->orderByDesc('created_at')->orderByDesc('id')->limit($limit + 1)->get();
        $hasMore = $blocks->count() > $limit;
        $items = $blocks->take($limit)->map(BlockPresenter::render(...))->all();

        return [
            'items' => $items,
            'next_cursor' => $hasMore ? self::encodeCursor($blocks->get($limit - 1)) : null,
        ];
    }

    /**
     * 解除拉黑：先非锁定读取定位用户对（取得锁键），拿用户对锁后用单条带本人条件与 ID 的
     * Eloquent DELETE 删除（影响行数为 0 即已被并发解除，按原口径 404）；提交后广播事件。
     *
     * @throws BusinessException 非法 UUID / 不存在 / 非本人 404
     * @throws Throwable 事务回滚后向全局异常处理器传播底层异常
     */
    public function unblock(string $actorUserId, string $blockId): void
    {
        if (strlen($blockId) !== 36 || !Uuid::isValid($blockId)) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '拉黑记录不存在', 404);
        }
        $actorUserId = strtolower($actorUserId);
        // 非锁定预读只为定位用户对（锁键）；记录的存续与归属由锁内的条件 DELETE 复核
        $blockedUserId = UserBlock::query()->scopes(['blockedBy' => [$actorUserId]])->whereKey($blockId)->value('blocked_user_id')
            ?? throw new BusinessException(ErrorCode::NOT_FOUND, '拉黑记录不存在', 404);

        DB::transaction(function () use ($actorUserId, $blockedUserId, $blockId): void {
            self::lockUserPair($actorUserId, $blockedUserId);
            if (UserBlock::query()->scopes(['blockedBy' => [$actorUserId]])->whereKey($blockId)->delete() === 0) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '拉黑记录不存在', 404);
            }

            DB::afterCommit(function () use ($actorUserId, $blockedUserId, $blockId): void {
                Event::emit('safety.user_unblocked', [
                    'blocker_user_id' => $actorUserId,
                    'blocked_user_id' => $blockedUserId,
                    'block_id' => $blockId,
                ]);
            });
        });
    }

    /**
     * 账号注销清理：单条原子 DELETE 删除该用户的全部双向拉黑，返回删除条数。
     * 监听 identity.user_deleted 调用；判定直查 PostgreSQL，无缓存需要失效。
     */
    public function cleanupForDeletedUser(string $userId): int
    {
        return UserBlock::query()->scopes(['involving' => [$userId]])->delete();
    }

    /** 双向拉黑判定：单目标双向 exists，直查 PostgreSQL（无缓存层，读写同源） */
    public function isMutuallyBlocked(string $userA, string $userB): bool
    {
        $userA = strtolower($userA);
        $userB = strtolower($userB);
        if ($userA === $userB) {
            return false;
        }

        return UserBlock::query()->scopes(['between' => [$userA, $userB]])->exists();
    }

    /** 用户的全量双向拉黑关联对端（一次 involving 并集读，小写输出） @return list<string> */
    public function getMutuallyBlockedUserIds(string $userId): array
    {
        return $this->involvingPeers($userId);
    }

    /**
     * 过滤掉与 viewer 双向拉黑的候选（捞罐 / 会话列表等场景用）。
     * 拉黑集合一次 involving 并集读得来，候选 ID 比较不区分大小写；输出保留原候选值与顺序。
     *
     * @param list<string> $candidateIds
     * @return list<string>
     */
    public function filterAllowedUserIds(string $viewerUserId, array $candidateIds): array
    {
        if ($candidateIds === []) {
            return [];
        }
        $blocked = array_flip($this->involvingPeers($viewerUserId));

        return array_values(array_filter(
            $candidateIds,
            static fn (string $candidate): bool => !isset($blocked[strtolower($candidate)]),
        ));
    }

    /** 用户对归一化为 [小, 大]：锁键与配对比较统一按小写字节序 */
    private static function orderedPair(string $userA, string $userB): array
    {
        [$userA, $userB] = [strtolower($userA), strtolower($userB)];

        return strcasecmp($userA, $userB) <= 0 ? [$userA, $userB] : [$userB, $userA];
    }

    /**
     * 一次 involving 读出双向并集的对端（小写、去重、去掉自身），供批量判定与过滤共用。
     *
     * @return list<string>
     */
    private function involvingPeers(string $userId): array
    {
        $userId = strtolower($userId);

        return UserBlock::query()->scopes(['involving' => [$userId]])->get(['blocker_user_id', 'blocked_user_id'])
            ->flatMap(static fn (UserBlock $block): array => [$block->blocker_user_id, $block->blocked_user_id])
            ->map(static fn (string $peer): string => strtolower($peer))
            ->unique()
            ->reject(static fn (string $peer): bool => $peer === $userId)
            ->values()
            ->all();
    }

    /**
     * 游标：base64url(JSON{t, id})；t 为该行 created_at 的 UTC ISO 字符串（带微秒），维持既有 /blocks 合约
     *
     * @throws JsonException
     */
    private static function encodeCursor(UserBlock $block): string
    {
        return KeysetCursor::encode($block->created_at?->utc()->format('Y-m-d\TH:i:s.uP'), $block->id);
    }
}
