<?php

declare(strict_types=1);

namespace app\Modules\Can\Service;

use app\Modules\Media\Facade\MediaFacade;
use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Can\Model\Can;
use app\Modules\Can\Model\CanParticipant;
use app\Modules\Can\Model\Sea;
use app\Modules\Can\Presenter\CanPresenter;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use app\support\HmacSigner;
use app\support\KeysetCursor;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use JsonException;
use Ramsey\Uuid\Uuid;

/**
 * 情绪海与文字罐头：发布、海列表分页、详情可见性与作者删除。
 *
 * 并发与事务约定：
 * - 写路径在单个 PG 事务内先经 Identity Facade 锁用户行并校验禁言 / 封禁 / 分身归属
 *   （行锁顺序 users → personas → cans → can_participants），再创建罐头与楼主 participant；
 *   敏感词初筛（纯 CPU DFA）在事务前执行，事务内零额外 I/O；
 * - 读路径直查 PostgreSQL：可见性与双向拉黑全部在库侧过滤（对端集合一次批量读，
 *   whereNotIn 排除后再分页，不存在过滤空缺页），keyset 游标绑定查询域（海 ID）；
 * - 详情 / 删除的不可见一律 404 CAN_NOT_FOUND，不区分原因（防枚举）。
 * 本服务无状态（不持连接），容器装配 singleton；CAN 载体解析（Safety TargetRegistry）
 * 复用 resolveVisibleCan()，可见性规则唯一实现。
 */
final readonly class CanService
{
    public function __construct(
        private IdentityFacadeInterface $identity,
        private SafetyFacadeInterface $safety,
        private CanPool $pool,
        private string $scopedTokenSecret,
    ) {
    }

    /**
     * 发布罐头：敏感词初筛 → 海校验 → 身份规则 → 同事务锁用户校验 + 建罐头 + 建楼主 participant。
     *
     * @return array CanPresenter 白名单视图
     * @throws BusinessException 敏感词 400 / 海不存在 404 / REAL 带分身或分身带守护标识 400 /
     *                          仅真身海发分身 400 / 禁言 403 / 封禁 403 / 分身无效 404
     * @noinspection PhpDocMissingThrowsInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。
     */
    public function createCan(
        string $userId,
        int $seaId,
        string $content,
        string $mode,
        ?string $personaId,
        ?string $visibility = null,
        ?bool $allowComment = null,
        ?bool $showGuardian = null,
        array $mediaIds = [],
    ): array {
        // 敏感词初筛：纯内存 DFA，零 I/O；命中 400 CONTENT_BLOCKED（不回显命中词）
        $this->safety->assertTextSafe($content);

        $sea = Sea::query()->whereKey($seaId)->first();
        if ($sea === null) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '情绪海不存在', 404);
        }
        $visibility ??= Can::VISIBILITY_PUBLIC;
        $allowComment ??= true;
        $showGuardian ??= false;

        if (!in_array($visibility, [Can::VISIBILITY_PUBLIC, Can::VISIBILITY_PRIVATE], true)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '可见性取值无效', 400);
        }
        if ($mode === CanParticipant::MODE_REAL && $personaId !== null) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '真身发言不能携带分身', 400);
        }
        if ($showGuardian && $mode !== CanParticipant::MODE_REAL) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '守护标识仅真身发言可开启', 400);
        }
        if ($sea->allow_real_only && $mode === CanParticipant::MODE_PERSONA) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '该情绪海仅允许真身发言', 400);
        }

        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        $can = DB::transaction(function () use ($userId, $sea, $content, $mode, $personaId, $visibility, $allowComment, $showGuardian, $mediaIds): Can {
            // 一次锁用户并校验禁言 / 封禁 / 分身归属（复用 Identity 既有规则；行锁顺序 users → personas）
            $this->identity->assertAuthorAllowedForWrite($userId, $mode, $personaId);

            $id = UuidV7::generate();
            // 计数显式写 0：新模型不回水 DB 默认值，保证 create 响应与读路径一致
            $can = Can::query()->create([
                'id' => $id,
                'sea_id' => $sea->id,
                'author_user_id' => $userId,
                'content' => $content,
                'media_items' => $mediaIds === [] ? [] : [MediaFacade::bind($userId, 'CAN_IMAGE', $mediaIds[0], $id)],
                'visibility' => $visibility,
                'allow_comment' => $allowComment,
                'show_guardian' => $showGuardian,
                'reply_count' => 0,
                'like_count' => 0,
                'created_at' => CarbonImmutable::now(),
            ]);
            CanParticipant::query()->create([
                'can_id' => $id,
                'user_id' => $userId,
                // 单帖身份：同帖稳定、跨帖不同；SCOPED_TOKEN_SECRET ≥ 32 字节由 HmacSigner 强制
                'scoped_token' => HmacSigner::scopedToken($id, $userId, $this->scopedTokenSecret),
                'identity_mode' => $mode,
                'persona_id' => $mode === CanParticipant::MODE_PERSONA ? $personaId : null,
            ]);

            // 捞罐池投影：提交后按 PG 当前状态入池 / 移出，失败只记日志不影响主流程
            DB::afterCommit(function () use ($id): void {
                $this->pool->projectById($id);
            });

            return $can;
        });

        return CanPresenter::renderMany([$can], $this->identity, $userId)[0];
    }

    /**
     * 海列表：对端拉黑集合一次批量读后在库侧 whereNotIn 过滤，再 keyset 分页取 limit+1，
     * 不存在「分页后才过滤」的空缺页或越界游标。
     *
     * @return array{items: list<array>, next_cursor: ?string}
     * @throws BusinessException 海不存在 404 / 游标非法或跨海复用 400
     * @throws JsonException 游标编码失败（理论不可达，created_at 恒为合法时间）
     */
    public function listBySea(string $viewerId, int $seaId, int $limit = 20, ?string $cursor = null): array
    {
        if (!Sea::query()->whereKey($seaId)->exists()) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '情绪海不存在', 404);
        }
        $limit = min(max($limit, 1), 50);

        $query = Can::query()->scopes(['inSea' => [$seaId], 'visibleTo' => [$viewerId]]);
        // 双向拉黑过滤在库侧完成（对端集合一次批量读，已小写归一化；作者与本人同岛不受影响）
        $blockedPeers = $this->safety->getMutuallyBlockedUserIds($viewerId);
        if ($blockedPeers !== []) {
            $query->whereNotIn('author_user_id', $blockedPeers);
        }
        if ($cursor !== null) {
            // 游标绑定查询域（海 ID）：从别的海（或别的列表）复用游标一律 400
            [$since, $sinceId] = KeysetCursor::decode($cursor, (string) $seaId);
            $query->where(static function ($q) use ($since, $sinceId): void {
                $q->where('created_at', '<', $since)
                    ->orWhere(static fn ($inner) => $inner->where('created_at', $since)->where('id', '<', $sinceId));
            });
        }

        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        /** @var Collection<int, Can> $page */
        $page = $rows->take($limit);

        return [
            'items' => CanPresenter::renderMany($page->all(), $this->identity, $viewerId),
            // 游标行取自库侧过滤后的整页（全部可见），保证翻页无缺口
            'next_cursor' => $hasMore ? self::encodeCursor($page->last(), $seaId) : null,
        ];
    }

    /**
     * 可见性读取的唯一实现：归一化载体 UUID 后按详情语义裁决——
     * DELETED 对所有人不存在；PRIVATE / SHADOW_HIDDEN 仅本人；PUBLIC 按双向拉黑过滤。
     * 不可见（含非法 UUID 形状）一律返回 null，调用方按各自口径兜底（详情 404 / 解析 null）。
     */
    public function resolveVisibleCan(string $canId, string $viewerId): ?Can
    {
        $canId = strtolower($canId);
        if (strlen($canId) !== 36 || !Uuid::isValid($canId)) {
            return null;
        }
        $can = Can::query()->whereKey($canId)->first();

        return ($can !== null && $this->judgeVisible($can, $viewerId)) ? $can : null;
    }

    /**
     * 可见性判定的持锁版（评论 / 共鸣等父罐写路径专用）：行锁 + 与 resolveVisibleCan
     * 完全同一套 judge 条件，杜绝三处条件漂移。不可见返回 null（调用方兜底 404），可见返回锁定的父罐行。
     */
    public function lockVisibleCan(string $canId, string $viewerId): ?Can
    {
        $canId = strtolower($canId);
        if (strlen($canId) !== 36 || !Uuid::isValid($canId)) {
            return null;
        }
        $can = Can::query()->whereKey($canId)->lockForUpdate()->first();

        return ($can !== null && $this->judgeVisible($can, $viewerId)) ? $can : null;
    }

    /**
     * 批量可见性判定（与单条 judgeVisible 共用 matchesVisibility 唯一条件集，供 CanNotificationFacade 预查拉黑集合避免 N+1）。
     *
     * @param array<string, mixed> $blockedSet 双向拉黑对端集合（小写 UUID 键）
     */
    public static function isVisibleWithBlockedSet(Can $can, string $viewerId, array $blockedSet): bool
    {
        return self::matchesVisibility(
            $can,
            $viewerId,
            static fn (string $authorId): bool => isset($blockedSet[$authorId]),
        );
    }

    /** 可见性判定（读路径与持锁写路径共用的唯一条件集） */
    private function judgeVisible(Can $can, string $viewerId): bool
    {
        return self::matchesVisibility(
            $can,
            $viewerId,
            fn (string $authorId): bool => $this->safety->isMutuallyBlocked($viewerId, $authorId),
        );
    }

    /** 单条与批量共用的罐头可见性唯一条件集 */
    private static function matchesVisibility(Can $can, string $viewerId, callable $isAuthorBlocked): bool
    {
        if ($can->visibility === Can::VISIBILITY_DELETED) {
            return false;
        }
        $viewerId = strtolower($viewerId);
        $authorId = strtolower($can->author_user_id);
        if ($authorId === $viewerId) {
            return true;
        }

        return $can->visibility === Can::VISIBILITY_PUBLIC && !$isAuthorBlocked($authorId);
    }

    /**
     * 罐头详情：可见性裁决后输出白名单视图（SHADOW_HIDDEN 出站映射 PUBLIC）。
     *
     * @throws BusinessException 不存在 / 不可见 404 CAN_NOT_FOUND
     */
    public function showCan(string $viewerId, string $canId): array
    {
        $can = $this->resolveVisibleCan($canId, $viewerId)
            ?? throw new BusinessException(ErrorCode::CAN_NOT_FOUND, '罐头不存在', 404);

        return CanPresenter::renderMany([$can], $this->identity, $viewerId)[0];
    }

    /**
     * 作者删除罐头：置 visibility = DELETED（软删除，行保留）。
     * 幂等：作者重复删除返回静默成功；其余（含不可见）一律 404，不区分原因。
     *
     * @throws BusinessException 不存在 / 非作者 404 CAN_NOT_FOUND
     * @noinspection PhpDocMissingThrowsInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。
     */
    public function deleteCan(string $viewerId, string $canId): void
    {
        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        DB::transaction(function () use ($viewerId, $canId): void {
            // 写路径显式行锁：锁父罐行（行锁顺序 users → cans；删除不涉及用户行写入）
            $canId = strtolower($canId);
            if (strlen($canId) !== 36 || !Uuid::isValid($canId)) {
                throw new BusinessException(ErrorCode::CAN_NOT_FOUND, '罐头不存在', 404);
            }
            $can = Can::query()->whereKey($canId)->lockForUpdate()->first()
                ?? throw new BusinessException(ErrorCode::CAN_NOT_FOUND, '罐头不存在', 404);
            if ($can->author_user_id !== $viewerId) {
                throw new BusinessException(ErrorCode::CAN_NOT_FOUND, '罐头不存在', 404);
            }
            if ($can->visibility === Can::VISIBILITY_DELETED) {
                return;
            }
            $can->visibility = Can::VISIBILITY_DELETED;
            MediaFacade::release('CAN_IMAGE', $can->id);
            $can->save();

            // 删除后移出捞罐池（提交后投影按 PG 当前状态执行）
            DB::afterCommit(function () use ($can): void {
                $this->pool->projectById($can->id);
            });
        });
    }

    /**
     * 海列表游标：base64url(JSON{t, id, s})；t 为该行 created_at 的 UTC ISO（带微秒），s 绑定海 ID
     *
     * @throws JsonException
     */
    private static function encodeCursor(Can $can, int $seaId): string
    {
        return KeysetCursor::encode($can->created_at?->utc()->format('Y-m-d\TH:i:s.uP'), $can->id, (string) $seaId);
    }
}
