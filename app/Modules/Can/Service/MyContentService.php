<?php

declare(strict_types=1);

namespace app\Modules\Can\Service;

use app\exception\BusinessException;
use app\Modules\Can\Model\Can;
use app\Modules\Can\Model\Comment;
use app\Modules\Can\Presenter\CanPresenter;
use app\Modules\Can\Presenter\CommentPresenter;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use app\support\KeysetCursor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use JsonException;

/**
 * 个人中心本人内容只读查询（M7）：我发布的罐头、我的评论、我的共鸣。
 *
 * 契约要点：
 * - 严格按登录人 user_id 归属过滤，跨情绪海合并真身与全部分身历史；
 * - 可见性（Can::scopeVisibleTo）与双向拉黑（SafetyFacadeInterface::getMutuallyBlockedUserIds）
 *   全部在数据库分页之前完成，无分页后过滤导致的空缺页；
 * - 游标复用 KeysetCursor（UTC 微秒 + UUID），域分别绑定 me:cans:{摘要} / me:comments:{摘要} /
 *   me:likes:{摘要}（沿用 M6 账号摘要口径，不携带明文 user_id）；
 * - 批量渲染复用 CanPresenter / CommentPresenter，跨罐隔离 scoped_token 与分身资料，零 N+1；
 * - 本服务纯只读、无状态（不持有登录人、Builder 或连接），容器装配 singleton。
 */
final readonly class MyContentService
{
    /** 我的评论中父罐正文预览上限（Unicode 字符数，纯文本不拼 HTML） */
    private const int CAN_PREVIEW_MAX_CHARS = 80;

    public function __construct(
        private IdentityFacadeInterface $identity,
        private SafetyFacadeInterface $safety,
    ) {
    }

    /**
     * 我发布的罐头：本人全部非 DELETED 罐头（含 PUBLIC / PRIVATE / SHADOW_HIDDEN），
     * 按 cans.(created_at DESC, id DESC) keyset 翻页。
     *
     * @return array{items: list<array>, next_cursor: ?string}
     *
     * @throws BusinessException 游标非法 / 跨域 / 跨账号 400
     * @throws JsonException
     */
    public function listMyCans(string $viewerId, int $limit = 20, ?string $cursor = null): array
    {
        $viewerId = strtolower($viewerId);
        $limit = min(max($limit, 1), 50);
        $scope = 'me:cans:' . self::viewerDigest($viewerId);
        $cursorBounds = $cursor !== null ? KeysetCursor::decode($cursor, $scope) : null;

        $query = Can::query()
            ->where('cans.author_user_id', $viewerId)
            ->scopes(['visibleTo' => [$viewerId]]);
        if ($cursorBounds !== null) {
            self::applyDescCursor($query, 'cans.created_at', 'cans.id', $cursorBounds[0], $cursorBounds[1]);
        }

        $rows = $query
            ->orderByDesc('cans.created_at')
            ->orderByDesc('cans.id')
            ->limit($limit + 1)
            ->get();
        $hasMore = $rows->count() > $limit;
        /** @var list<Can> $page */
        $page = $rows->take($limit)->all();
        $last = $page !== [] ? $page[array_key_last($page)] : null;

        return [
            'items' => CanPresenter::renderMany($page, $this->identity, $viewerId),
            'next_cursor' => $hasMore && $last !== null
                ? self::encodeCursor($last->created_at, $last->id, $scope)
                : null,
        ];
    }

    /**
     * 我的评论：本人全部非 DELETED 评论（含折叠占位与给自己写的评论，同罐多条不合并），
     * 在库侧分页前按可见父罐与双向拉黑过滤，按 comments.(created_at DESC, id DESC) 翻页。
     *
     * @return array{items: list<array{comment: array, can: array{id: string, sea_id: int, content_preview: string}}>, next_cursor: ?string}
     *
     * @throws BusinessException 游标非法 / 跨域 / 跨账号 400
     * @throws JsonException
     */
    public function listMyComments(string $viewerId, int $limit = 20, ?string $cursor = null): array
    {
        $viewerId = strtolower($viewerId);
        $limit = min(max($limit, 1), 50);
        $scope = 'me:comments:' . self::viewerDigest($viewerId);
        $cursorBounds = $cursor !== null ? KeysetCursor::decode($cursor, $scope) : null;

        $blockedPeers = $this->safety->getMutuallyBlockedUserIds($viewerId);
        $visibleCans = self::visibleCansQuery($viewerId, $blockedPeers)
            ->select(['cans.id', 'cans.sea_id', 'cans.author_user_id', 'cans.content']);

        $query = Comment::query()
            ->where('comments.author_user_id', $viewerId)
            ->scopes(['notDeleted'])
            ->joinSub($visibleCans, 'visible_cans', 'visible_cans.id', '=', 'comments.can_id')
            ->select([
                'comments.*',
                'visible_cans.sea_id as parent_sea_id',
                'visible_cans.author_user_id as parent_author_user_id',
                'visible_cans.content as parent_content',
            ]);
        if ($cursorBounds !== null) {
            self::applyDescCursor($query, 'comments.created_at', 'comments.id', $cursorBounds[0], $cursorBounds[1]);
        }

        $rows = $query
            ->orderByDesc('comments.created_at')
            ->orderByDesc('comments.id')
            ->limit($limit + 1)
            ->get();
        $hasMore = $rows->count() > $limit;
        /** @var list<Comment> $page */
        $page = $rows->take($limit)->all();

        $canAuthorIdsByCanId = [];
        foreach ($page as $comment) {
            $canAuthorIdsByCanId[$comment->can_id] = (string) $comment->getAttribute('parent_author_user_id');
        }
        $commentViews = CommentPresenter::renderManyWithCanOwners($page, $canAuthorIdsByCanId, $this->identity, $blockedPeers);

        $items = [];
        foreach ($page as $index => $comment) {
            $items[] = [
                'comment' => $commentViews[$index],
                'can' => [
                    'id' => $comment->can_id,
                    'sea_id' => (int) $comment->getAttribute('parent_sea_id'),
                    'content_preview' => mb_substr(
                        (string) $comment->getAttribute('parent_content'),
                        0,
                        self::CAN_PREVIEW_MAX_CHARS,
                        'UTF-8',
                    ),
                ],
            ];
        }

        $last = $page !== [] ? $page[array_key_last($page)] : null;

        return [
            'items' => $items,
            'next_cursor' => $hasMore && $last !== null
                ? self::encodeCursor($last->created_at, $last->id, $scope)
                : null,
        ];
    }

    /**
     * 我的共鸣：仅返回 can_likes 当前有效行（含自赞），在库侧分页前按可见父罐与双向拉黑过滤，
     * 按 can_likes.(created_at DESC, can_id DESC) 翻页；liked_at 与 can.created_at 分开返回。
     *
     * @return array{items: list<array{liked_at: string, can: array}>, next_cursor: ?string}
     *
     * @throws BusinessException 游标非法 / 跨域 / 跨账号 400
     * @throws JsonException
     */
    public function listMyLikes(string $viewerId, int $limit = 20, ?string $cursor = null): array
    {
        $viewerId = strtolower($viewerId);
        $limit = min(max($limit, 1), 50);
        $scope = 'me:likes:' . self::viewerDigest($viewerId);
        $cursorBounds = $cursor !== null ? KeysetCursor::decode($cursor, $scope) : null;

        $blockedPeers = $this->safety->getMutuallyBlockedUserIds($viewerId);
        $query = self::visibleCansQuery($viewerId, $blockedPeers)
            ->join('can_likes', static function ($join) use ($viewerId): void {
                $join->on('can_likes.can_id', '=', 'cans.id')
                    ->where('can_likes.user_id', '=', $viewerId);
            })
            ->select(['cans.*', 'can_likes.created_at as liked_at']);
        if ($cursorBounds !== null) {
            self::applyDescCursor($query, 'can_likes.created_at', 'can_likes.can_id', $cursorBounds[0], $cursorBounds[1]);
        }

        $rows = $query
            ->orderByDesc('can_likes.created_at')
            ->orderByDesc('can_likes.can_id')
            ->limit($limit + 1)
            ->get();
        $hasMore = $rows->count() > $limit;
        /** @var list<Can> $page */
        $page = $rows->take($limit)->all();

        // 以本次查询实际命中的共鸣行集合渲染 liked_by_me，避免二次批查与并发取消导致快照漂移
        $knownLikedCanIds = array_map(static fn (Can $can): string => $can->id, $page);
        $canViews = CanPresenter::renderMany($page, $this->identity, $viewerId, $knownLikedCanIds);

        $items = [];
        foreach ($page as $index => $can) {
            $likedAt = self::parseTimestamp((string) $can->getAttribute('liked_at'));
            $items[] = [
                'liked_at' => $likedAt->toIso8601String(),
                'can' => $canViews[$index],
            ];
        }

        $last = $page !== [] ? $page[array_key_last($page)] : null;

        return [
            'items' => $items,
            'next_cursor' => $hasMore && $last !== null
                ? self::encodeCursor(self::parseTimestamp((string) $last->getAttribute('liked_at')), $last->id, $scope)
                : null,
        ];
    }

    /**
     * 可见父罐查询（我的共鸣与我的评论共享唯一构造逻辑）：
     * Can::scopeVisibleTo 负责排除 DELETED 与非本人私有/暗隐藏，再叠加双向拉黑库侧排除。
     *
     * @param list<string> $blockedPeers 读者的双向拉黑对端（小写）
     */
    private static function visibleCansQuery(string $viewerId, array $blockedPeers): Builder
    {
        $query = Can::query()->scopes(['visibleTo' => [$viewerId]]);
        if ($blockedPeers !== []) {
            $query->whereNotIn('cans.author_user_id', $blockedPeers);
        }

        return $query;
    }

    /**
     * 双列降序 keyset 边界：先以 time <= since 命中 B-tree 索引范围定位（深页免从头扫描），
     * 再用 (time < since OR id < sinceId) 精确切分同微秒记录。
     */
    private static function applyDescCursor(
        Builder $query,
        string $timeColumn,
        string $idColumn,
        string $since,
        string $sinceId,
    ): void {
        $query->where($timeColumn, '<=', $since)
            ->where(static function (Builder $q) use ($timeColumn, $idColumn, $since, $sinceId): void {
                $q->where($timeColumn, '<', $since)
                    ->orWhere($idColumn, '<', $sinceId);
            });
    }

    /** 游标查询域摘要（沿用 M6 口径：sha256(viewerId) 前 16 位，避免 base64 游标携带明文账号） */
    private static function viewerDigest(string $viewerId): string
    {
        return substr(hash('sha256', $viewerId), 0, 16);
    }

    /** 明确解析 PostgreSQL timestamptz 原始串并转 UTC，保留完整微秒精度 */
    private static function parseTimestamp(string $raw): CarbonImmutable
    {
        return CarbonImmutable::parse($raw)->utc();
    }

    /** @throws JsonException */
    private static function encodeCursor(?CarbonImmutable $time, string $id, string $scope): string
    {
        return KeysetCursor::encode($time?->utc()->format('Y-m-d\TH:i:s.uP'), $id, $scope);
    }
}
