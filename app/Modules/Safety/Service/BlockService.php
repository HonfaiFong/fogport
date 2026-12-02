<?php

declare(strict_types=1);

namespace app\Modules\Safety\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Safety\Model\UserBlock;
use app\Modules\Safety\Presenter\BlockPresenter;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use JsonException;
use Ramsey\Uuid\Uuid;
use Webman\Event\Event;

/**
 * 穿透马甲拉黑：写入、列表、解除、注销清理与双向判定。
 *
 * 并发约定：写入走 Eloquent 模型创建，复合主键冲突由 UniqueConstraintViolationException 映射为 409。
 * 缓存失效与事件一律 DB::afterCommit()；事务内禁止任何 Redis I/O。
 * 本服务依赖 BlockCache（Redis 连接），容器装配必须用 bind。
 */
final readonly class BlockService
{
    /** 游标时间的严格形状：ISO-8601 带偏移（Z 或 ±HH:MM），微秒可选 */
    private const string CURSOR_TIME_PATTERN = '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/';

    public function __construct(private TargetRegistry $registry, private BlockCache $cache)
    {
    }

    /**
     * 穿透马甲拉黑：解析目标 → 禁自拉黑 → 幂等写入 → 提交后失效双端缓存并广播事件。
     *
     * @return array BlockPresenter 白名单视图
     * @throws BusinessException 载体无效 400 / 目标不存在 404 / 自拉黑 30003 / 重复拉黑 30002
     */
    public function blockByTarget(string $actorUserId, string $targetType, string $targetId): array
    {
        $resolved = $this->registry->resolve($targetType, $targetId, $actorUserId);
        if ($resolved->targetUserId === $actorUserId) {
            throw new BusinessException(ErrorCode::CANNOT_BLOCK_SELF, '不能拉黑自己', 400);
        }

        return $this->blockUsersInternal($actorUserId, $resolved->targetUserId, $resolved->sourceType, $resolved->displayLabel);
    }

    /**
     * 直接写入一条拉黑关系（内部写入与测试入口）。载体解析语义由调用方负责。
     *
     * @return array BlockPresenter 白名单视图
     * @throws BusinessException 自拉黑 30003 / 重复拉黑 30002
     * @noinspection PhpDocMissingThrowsInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。
     */
    public function blockUsersInternal(string $blockerUserId, string $blockedUserId, string $sourceType, string $displayLabel): array
    {
        if ($blockerUserId === $blockedUserId) {
            throw new BusinessException(ErrorCode::CANNOT_BLOCK_SELF, '不能拉黑自己', 400);
        }

        try {
            /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
            $block = DB::transaction(function () use ($blockerUserId, $blockedUserId, $sourceType, $displayLabel): UserBlock {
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
                    $this->cache->invalidate($blockerUserId, $blockedUserId);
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
     * 拉黑列表：游标分页（keyset，按 created_at DESC + id DESC），默认 20、最大 50。
     *
     * @return array{items: list<array>, next_cursor: ?string}
     * @throws BusinessException 游标非法时 400
     */
    public function listForUser(string $userId, int $limit = 20, ?string $cursor = null): array
    {
        $limit = min(max($limit, 1), 50);
        $query = UserBlock::query()->blockedBy($userId);
        if ($cursor !== null) {
            [$since, $sinceId] = self::decodeCursor($cursor);
            $query->where(static function ($q) use ($since, $sinceId): void {
                $q->where('created_at', '<', $since)
                    ->orWhere(static fn ($inner) => $inner->where('created_at', $since)->where('id', '<', $sinceId));
            });
        }

        $blocks = $query->orderByDesc('created_at')->orderByDesc('id')->limit($limit + 1)->get();
        $hasMore = $blocks->count() > $limit;
        $items = $blocks->take($limit)->map(BlockPresenter::render(...))->all();

        return [
            'items' => $items,
            'next_cursor' => $hasMore ? self::encodeCursor($blocks->get($limit - 1)) : null,
        ];
    }

    /**
     * 解除拉黑：只认发起者本人的记录，按 id 删除；提交后失效双端缓存并广播事件。
     *
     * @throws BusinessException 非法 UUID / 不存在 / 非本人 404
     * @noinspection PhpDocMissingThrowsInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。
     */
    public function unblock(string $actorUserId, string $blockId): void
    {
        if (strlen($blockId) !== 36 || !Uuid::isValid($blockId)) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '拉黑记录不存在', 404);
        }

        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        DB::transaction(function () use ($actorUserId, $blockId): void {
            $block = UserBlock::query()->blockedBy($actorUserId)->whereKey($blockId)->lockForUpdate()->first()
                ?? throw new BusinessException(ErrorCode::NOT_FOUND, '拉黑记录不存在', 404);
            $blockedUserId = $block->blocked_user_id;
            $block->delete();

            DB::afterCommit(function () use ($actorUserId, $blockedUserId, $blockId): void {
                $this->cache->invalidate($actorUserId, $blockedUserId);
                Event::emit('safety.user_unblocked', [
                    'blocker_user_id' => $actorUserId,
                    'blocked_user_id' => $blockedUserId,
                    'block_id' => $blockId,
                ]);
            });
        });
    }

    /**
     * 账号注销清理：删除该用户的全部双向拉黑，返回删除条数。
     * 监听 identity.user_deleted 调用；提交后失效自身及所有受影响对端的缓存。
     *
     * @noinspection PhpDocMissingThrowsInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。
     */
    public function cleanupForDeletedUser(string $userId): int
    {
        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        return DB::transaction(function () use ($userId): int {
            $rows = UserBlock::query()
                ->involving($userId)
                ->lockForUpdate()
                ->get(['id', 'blocker_user_id', 'blocked_user_id']);

            if ($rows->isNotEmpty()) {
                UserBlock::query()->whereIn('id', $rows->pluck('id')->all())->delete();
            }

            $affected = [$userId];
            foreach ($rows as $row) {
                $affected[] = $row->blocker_user_id;
                $affected[] = $row->blocked_user_id;
            }
            $uniqueAffected = array_values(array_unique($affected));

            DB::afterCommit(function () use ($uniqueAffected): void {
                $this->cache->invalidate(...$uniqueAffected);
            });

            return $rows->count();
        });
    }

    /** 双向拉黑判定（走 BlockCache，未命中回源 PG 并回填缓存） */
    public function isMutuallyBlocked(string $userA, string $userB): bool
    {
        return $this->cache->isMutuallyBlocked($userA, $userB);
    }

    /** 用户的全量双向拉黑关联对端 @return list<string> */
    public function getMutuallyBlockedUserIds(string $userId): array
    {
        return $this->cache->getBlockedIds($userId);
    }

    /**
     * 过滤掉与 viewer 双向拉黑的候选（捞罐 / 会话列表等场景用）。
     * 拉黑集合成员已归一化为小写，候选 ID 比较不区分大小写；输出保留原候选值与顺序。
     *
     * @param list<string> $candidateIds
     * @return list<string>
     */
    public function filterAllowedUserIds(string $viewerUserId, array $candidateIds): array
    {
        if ($candidateIds === []) {
            return [];
        }
        $blocked = array_flip($this->cache->getBlockedIds($viewerUserId));

        return array_values(array_filter(
            $candidateIds,
            static fn (string $candidate): bool => !isset($blocked[strtolower($candidate)]),
        ));
    }

    /** 游标：base64url(JSON{t, id})；t 为该行 created_at 的 UTC ISO 字符串（带微秒，keyset 比较需要与列值精确对齐） */
    private static function encodeCursor(UserBlock $block): string
    {
        $payload = json_encode(['t' => $block->created_at?->utc()->format('Y-m-d\TH:i:s.uP'), 'id' => $block->id], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
    }

    /** @return array{0: string, 1: string} created_at（带偏移 ISO，含微秒）与 id */
    /** @throws BusinessException 游标非法时 400（不区分具体原因，且绝不 500） */
    private static function decodeCursor(string $cursor): array
    {
        $payload = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($payload === false) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '分页游标无效', 400);
        }
        try {
            $data = json_decode($payload, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '分页游标无效', 400);
        }
        // JSON 标量（'"hello"' / 123 / null 等）先挡在取下标之前，避免 TypeError 变 500
        if (!is_array($data)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '分页游标无效', 400);
        }
        $time = $data['t'] ?? null;
        $id = $data['id'] ?? null;
        if (!is_string($time) || !is_string($id) || strlen($id) !== 36 || !Uuid::isValid($id)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '分页游标无效', 400);
        }
        // strtotime 会放行 "now" / "+1 day" 等相对时间，传给 PostgreSQL 的 timestamptz 比较会 500：
        // 先按严格 ISO-8601（带偏移，微秒可选）校验形状，再让 DateTimeImmutable 复核真实日期
        if (preg_match(self::CURSOR_TIME_PATTERN, $time) !== 1) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '分页游标无效', 400);
        }
        try {
            new DateTimeImmutable($time);
        } catch (\Exception) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '分页游标无效', 400);
        }

        return [$time, $id];
    }
}
