<?php

declare(strict_types=1);

namespace app\Modules\Can\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Can\Enum\CommentDirection;
use app\Modules\Can\Model\CanParticipant;
use app\Modules\Can\Model\Comment;
use app\Modules\Can\Model\Sea;
use app\Modules\Can\Presenter\CommentPresenter;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use app\support\HmacSigner;
use app\support\KeysetCursor;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use JsonException;
use Ramsey\Uuid\Uuid;
use Webman\Event\Event;

/**
 * 评论：单帖身份锁定下的楼层发言、旧→新 keyset 分页、锚点定位与双向翻页（M8）与出站白名单。
 *
 * 并发与事务约定：
 * - 发评在单个 PG 事务内：Identity Facade 锁用户校验（users → personas）→ 锁父罐行复核
 *   可见性 / 拉黑 / allow_comment / allow_real_only → 校验引用与身份锁 → 写评论 → reply_count +1；
 * - 敏感词初筛（纯 CPU DFA）在事务前执行；
 * - 首次评论写入 can_participants（首条身份锁定全帖）；已有身份的模式 / 分身不一致 409 CAN_IDENTITY_LOCKED；
 * - 列表：可见性与双向拉黑全部库侧过滤，旧→新 keyset 游标绑定查询域（can:{canId}）；
 *   出站白名单（FOLDED 占位、引用可见性、作者脱敏渲染）统一在 CommentPresenter。
 * 本服务无状态（不持连接），容器装配 singleton。
 */
final readonly class CommentService
{
    public function __construct(
        private IdentityFacadeInterface $identity,
        private SafetyFacadeInterface $safety,
        private CanService $cans,
        private CanPool $pool,
        private string $scopedTokenSecret,
    ) {
    }

    /**
     * 发表评论。
     *
     * @return array 评论白名单视图
     * @throws BusinessException 罐头不可见 404 CAN_NOT_FOUND / 敏感词或参数 400 /
     *                          引用不可见 404 COMMENT_NOT_FOUND / 已关评论 403 COMMENT_NOT_ALLOWED /
     *                          身份锁冲突 409 CAN_IDENTITY_LOCKED
     * @noinspection PhpDocMissingThrowsInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。
     */
    public function postComment(
        string $userId,
        string $canId,
        string $content,
        string $mode,
        ?string $personaId,
        ?string $replyToId = null,
    ): array {
        // 敏感词初筛：纯内存 DFA，事务前执行
        $this->safety->assertTextSafe($content);
        if ($mode === CanParticipant::MODE_REAL && $personaId !== null) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '真身发言不能携带分身', 400);
        }
        // persona_id 归一化为小写（与 PG uuid 同一语义）：首评身份锁的严格比较与后续续评一致，
        // 大写入参不会在库里以小写落库后再比较时被误判为「身份不一致」
        $personaId = $personaId === null ? null : strtolower($personaId);
        $replyToId = $replyToId === null ? null : strtolower($replyToId);

        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        [$comment, $can] = DB::transaction(function () use ($userId, $canId, $content, $mode, $personaId, $replyToId): array {
            // 锁用户行并校验禁言 / 封禁 / 分身归属（行锁顺序 users → personas → cans）
            $this->identity->assertAuthorAllowedForWrite($userId, $mode, $personaId);

            // 父罐可见性：与详情 / 共鸣 / Safety 解析共享同一持锁判定（CanService::lockVisibleCan）
            $can = $this->cans->lockVisibleCan($canId, $userId)
                ?? throw new BusinessException(ErrorCode::CAN_NOT_FOUND, '罐头不存在', 404);

            // 海的 allow_real_only 对评论同样生效
            $sea = Sea::query()->whereKey($can->sea_id)->first();
            if ($sea?->allow_real_only && $mode === CanParticipant::MODE_PERSONA) {
                throw new BusinessException(ErrorCode::INVALID_PARAM, '该情绪海仅允许真身发言', 400);
            }

            // 已关评论：对所有人关闭（含楼主）
            if (!$can->allow_comment) {
                throw new BusinessException(ErrorCode::COMMENT_NOT_ALLOWED, '该罐头已关闭评论', 403);
            }

            // 引用必须同罐且当前用户可见 NORMAL，否则 404 COMMENT_NOT_FOUND；返回已验证的目标评论以复用作者
            $replyTarget = null;
            if ($replyToId !== null) {
                $replyTarget = self::assertReplyTargetVisible($can->id, $replyToId, $userId, $this->safety);
            }

            // 首条评论锁定全帖身份；已有身份的模式 / 分身必须与本次完全一致
            $participant = CanParticipant::query()->scopes(['ofParticipant' => [$can->id, $userId]])->lockForUpdate()->first();
            if ($participant === null) {
                CanParticipant::query()->create([
                    'can_id' => $can->id,
                    'user_id' => $userId,
                    'scoped_token' => HmacSigner::scopedToken($can->id, $userId, $this->scopedTokenSecret),
                    'identity_mode' => $mode,
                    'persona_id' => $mode === CanParticipant::MODE_PERSONA ? $personaId : null,
                ]);
            } elseif (!$this->identityMatches($participant, $mode, $personaId)) {
                throw new BusinessException(ErrorCode::CAN_IDENTITY_LOCKED, '本罐身份已锁定，与首条发言不一致', 409);
            }

            $comment = Comment::query()->create([
                'id' => UuidV7::generate(),
                'can_id' => $can->id,
                'author_user_id' => $userId,
                'reply_to_id' => $replyToId,
                'content' => $content,
                'status' => Comment::STATUS_NORMAL,
                'created_at' => CarbonImmutable::now(),
            ]);

            // reply_count 与实际变化同事务：父罐行已持锁，直接保存
            $can->reply_count += 1;
            $can->save();

            // 捞罐池投影：回复数变化影响池内分数衰减，提交后按 PG 当前状态重算
            DB::afterCommit(function () use ($can): void {
                $this->pool->projectById($can->id);
            });

            // 互动通知事件：按接收人矩阵排除内部账号自互动（含同账号不同分身），只捕获规范化标量
            $actorId = strtolower($userId);
            $notificationEvent = null;
            if ($replyTarget !== null) {
                $recipientId = strtolower($replyTarget->author_user_id);
                if ($recipientId !== $actorId) {
                    $notificationEvent = ['can.replied', [
                        'recipient_id' => $recipientId,
                        'can_id' => strtolower($can->id),
                        'comment_id' => strtolower($comment->id),
                        'reply_to_id' => strtolower($replyTarget->id),
                    ]];
                }
            } else {
                $recipientId = strtolower($can->author_user_id);
                if ($recipientId !== $actorId) {
                    $notificationEvent = ['can.commented', [
                        'recipient_id' => $recipientId,
                        'can_id' => strtolower($can->id),
                        'comment_id' => strtolower($comment->id),
                    ]];
                }
            }
            if ($notificationEvent !== null) {
                [$eventName, $eventPayload] = $notificationEvent;
                DB::afterCommit(static function () use ($eventName, $eventPayload): void {
                    Event::emit($eventName, $eventPayload);
                });
            }

            return [$comment, $can];
        });

        $blockedPeers = $this->safety->getMutuallyBlockedUserIds($userId);

        return CommentPresenter::renderMany([$comment], $can, $this->identity, $blockedPeers)[0];
    }

    /**
     * 评论列表：旧→新 keyset 分页；可见性（父罐）与双向拉黑全部库侧过滤。
     *
     * @return array{items: list<array>, next_cursor: ?string}
     * @throws BusinessException 罐头不可见 404 / 游标非法或跨罐复用 400
     * @throws JsonException 游标编码失败（理论不可达，created_at 恒为合法时间）
     * @noinspection LaravelSimplifyOrderByInspection keyset 翻页需要 (created_at, id) 双列稳定排序
     */
    public function listComments(string $viewerId, string $canId, int $limit = 20, ?string $cursor = null): array
    {
        // 父罐可见性与详情同口径（复用 CanService 的唯一实现）
        $can = $this->cans->resolveVisibleCan($canId, $viewerId)
            ?? throw new BusinessException(ErrorCode::CAN_NOT_FOUND, '罐头不存在', 404);
        $limit = min(max($limit, 1), 50);

        $query = Comment::query()->scopes(['ofCan' => [$can->id], 'notDeleted']);
        // 双向拉黑作者库侧排除（对端集合一次批量读），分页在过滤之后
        $blockedPeers = $this->safety->getMutuallyBlockedUserIds($viewerId);
        if ($blockedPeers !== []) {
            $query->whereNotIn('author_user_id', $blockedPeers);
        }
        if ($cursor !== null) {
            // 旧→新（ASC）keyset；游标绑定查询域（罐头 ID），跨罐复用一律 400
            [$since, $sinceId] = KeysetCursor::decode($cursor, 'can:' . $can->id);
            $query->where(static function ($q) use ($since, $sinceId): void {
                $q->where('created_at', '>', $since)
                    ->orWhere(static fn ($inner) => $inner->where('created_at', $since)->where('id', '>', $sinceId));
            });
        }

        // keyset 翻页必须 (created_at, id) 双列稳定排序，检查建议不适用
        // keyset 翻页必须 (created_at, id) 双列稳定排序，检查建议不适用
        $rows = $query->orderBy('created_at')->orderBy('id')->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        /** @var \Illuminate\Database\Eloquent\Collection<int, Comment> $page */
        $page = $rows->take($limit);

        return [
            'items' => CommentPresenter::renderMany($page, $can, $this->identity, $blockedPeers),
            'next_cursor' => $hasMore ? self::encodeCursor($page->last(), $can->id) : null,
        ];
    }

    /**
     * 评论精准定位（M8）：以锚点评论为中心，前后各取 radius 条周边评论，
     * 合并为旧→新单页（锚点只出现一次），并给出向更旧 / 更新继续翻页的游标。
     *
     * 鉴权顺序：先按现有规则裁决父罐可见性（resolveVisibleCan 唯一实现），再查同罐锚点。
     * 锚点不可定位（跨罐、已删、折叠、作者被双向拉黑、形状非法）统一 404，不泄露隐藏原因；
     * 周边评论遵循评论列表同一规则（折叠占位、删除与拉黑过滤、引用失效出站归 null），
     * 整页批量渲染作者与引用（零 N+1）。纯只读，不写任何状态。
     *
     * @return array{items: list<array>, anchor_id: string, older_cursor: ?string, newer_cursor: ?string}
     * @throws BusinessException 罐头不可见 404 CAN_NOT_FOUND / 锚点不可定位 404 COMMENT_NOT_FOUND
     * @throws JsonException 游标编码失败（理论不可达，created_at 恒为合法时间）
     * @noinspection LaravelSimplifyOrderByInspection keyset 翻页需要 (created_at, id) 双列稳定排序
     */
    public function commentContext(string $viewerId, string $canId, string $commentId, int $radius = 10): array
    {
        $viewerId = strtolower($viewerId);
        $can = $this->cans->resolveVisibleCan($canId, $viewerId)
            ?? throw new BusinessException(ErrorCode::CAN_NOT_FOUND, '罐头不存在', 404);
        $commentId = strtolower($commentId);
        if (strlen($commentId) !== 36 || !Uuid::isValid($commentId)) {
            throw new BusinessException(ErrorCode::COMMENT_NOT_FOUND, '评论不存在', 404);
        }
        $blockedPeers = $this->safety->getMutuallyBlockedUserIds($viewerId);

        // 锚点可见性：同罐、未折叠未删除且作者未被拉黑（本人评论不受拉黑过滤影响）
        $anchor = Comment::query()->scopes(['ofCan' => [$can->id]])->whereKey($commentId)->first();
        if ($anchor === null
            || $anchor->status !== Comment::STATUS_NORMAL
            || ($anchor->author_user_id !== $viewerId && in_array(strtolower($anchor->author_user_id), $blockedPeers, true))) {
            throw new BusinessException(ErrorCode::COMMENT_NOT_FOUND, '评论不存在', 404);
        }
        $anchorTime = $anchor->created_at->utc()->format('Y-m-d\TH:i:s.uP');

        // 较旧 / 较新侧各取 radius+1 条（末条为「还有更多」探测行，切片内已丢弃），合并为旧→新且锚点只出现一次
        [$olderKept, $hasMoreOlder] = self::fetchContextSlice($can->id, $blockedPeers, $anchorTime, $anchor->id, CommentDirection::Older, $radius);
        [$newerKept, $hasMoreNewer] = self::fetchContextSlice($can->id, $blockedPeers, $anchorTime, $anchor->id, CommentDirection::Newer, $radius);

        $page = [...$olderKept, $anchor, ...$newerKept];

        return [
            'items' => CommentPresenter::renderMany($page, $can, $this->identity, $blockedPeers),
            'anchor_id' => $anchor->id,
            // 游标取当前页可见边界项（严格不含边界继续翻页），无更多时为 null
            'older_cursor' => $hasMoreOlder
                ? self::encodeContextCursor($olderKept[0], $can->id, CommentDirection::Older, $viewerId)
                : null,
            'newer_cursor' => $hasMoreNewer
                ? self::encodeContextCursor($newerKept[array_key_last($newerKept)], $can->id, CommentDirection::Newer, $viewerId)
                : null,
        ];
    }

    /**
     * 评论上下文单侧翻页（M8）：沿请求方向严格不含边界继续，返回项与上下文一致保持旧→新
     * （older 侧服务端倒排取数后反转），前端可直接顺序拼接、无重复遗漏。
     * 上下文游标独立绑定本人摘要、can_id 与方向：原单罐评论游标 / 跨方向 / 跨罐 / 跨账号一律 400。
     *
     * @return array{items: list<array>, next_cursor: ?string}
     * @throws BusinessException 罐头不可见 404 CAN_NOT_FOUND / 游标非法或跨域 400
     * @throws JsonException 游标编码失败（理论不可达，created_at 恒为合法时间）
     * @noinspection LaravelSimplifyOrderByInspection keyset 翻页需要 (created_at, id) 双列稳定排序
     */
    public function commentContextPage(string $viewerId, string $canId, CommentDirection $direction, string $cursor, int $limit = 20): array
    {
        $viewerId = strtolower($viewerId);
        $can = $this->cans->resolveVisibleCan($canId, $viewerId)
            ?? throw new BusinessException(ErrorCode::CAN_NOT_FOUND, '罐头不存在', 404);
        $blockedPeers = $this->safety->getMutuallyBlockedUserIds($viewerId);
        [$since, $sinceId] = KeysetCursor::decode($cursor, self::contextPageScope($can->id, $direction, $viewerId));

        // 严格不含边界继续沿请求方向翻页；切片保持旧→新
        [$page, $hasMore] = self::fetchContextSlice($can->id, $blockedPeers, $since, $sinceId, $direction, $limit);
        // 游标行取本页可见边界项：older 用最旧项，newer 用最新项（严格不含边界继续）
        $boundary = $page !== [] ? ($direction === CommentDirection::Older ? $page[0] : $page[array_key_last($page)]) : null;

        return [
            'items' => CommentPresenter::renderMany($page, $can, $this->identity, $blockedPeers),
            'next_cursor' => $hasMore && $boundary !== null
                ? self::encodeContextCursor($boundary, $can->id, $direction, $viewerId)
                : null,
        ];
    }

    /**
     * 定位两侧与单侧翻页共用的上下文切片：keyset 严格不含 (sinceTime, sinceId) 边界，
     * 取 limit+1 条探测「还有更多」，末条（探测行）不出站；older 侧倒排取数后反转，
     * 返回项一律旧→新（values 重建列表键，Collection::reverse 会保留原键）。
     *
     * @param list<string> $blockedPeers
     * @return array{0: list<Comment>, 1: bool} [旧→新切片（≤limit 条）, 是否还有更多]
     */
    private static function fetchContextSlice(string $canId, array $blockedPeers, string $sinceTime, string $sinceId, CommentDirection $direction, int $limit): array
    {
        $query = self::contextQuery($canId, $blockedPeers);
        if ($direction === CommentDirection::Older) {
            $rows = $query
                ->where('created_at', '<=', $sinceTime)
                ->where(static function ($q) use ($sinceTime, $sinceId): void {
                    $q->where('created_at', '<', $sinceTime)->orWhere('id', '<', $sinceId);
                })
                ->orderByDesc('created_at')->orderByDesc('id')
                ->limit($limit + 1)
                ->get();

            return [$rows->take($limit)->reverse()->values()->all(), $rows->count() > $limit];
        }

        $rows = $query
            ->where('created_at', '>=', $sinceTime)
            ->where(static function ($q) use ($sinceTime, $sinceId): void {
                $q->where('created_at', '>', $sinceTime)->orWhere('id', '>', $sinceId);
            })
            ->orderBy('created_at')->orderBy('id')
            ->limit($limit + 1)
            ->get();

        return [$rows->take($limit)->all(), $rows->count() > $limit];
    }

    /** 定位与单侧翻页共用的周边评论查询：同罐、排除已删除、拉黑作者库侧排除 */
    private static function contextQuery(string $canId, array $blockedPeers): Builder
    {
        $query = Comment::query()->scopes(['ofCan' => [$canId], 'notDeleted']);
        if ($blockedPeers !== []) {
            $query->whereNotIn('author_user_id', $blockedPeers);
        }

        return $query;
    }

    /** 上下文游标查询域：独立绑定本人摘要、can_id 与方向（与原单罐评论游标 can:{canId} 互不相通） */
    private static function contextPageScope(string $canId, CommentDirection $direction, string $viewerId): string
    {
        return 'can-context:' . $canId . ':' . $direction->value . ':' . substr(hash('sha256', $viewerId), 0, 16);
    }

    /**
     * @throws JsonException
     */
    private static function encodeContextCursor(Comment $comment, string $canId, CommentDirection $direction, string $viewerId): string
    {
        return KeysetCursor::encode(
            $comment->created_at->utc()->format('Y-m-d\TH:i:s.uP'),
            $comment->id,
            self::contextPageScope($canId, $direction, $viewerId),
        );
    }

    /** 同罐首条身份锁定：模式与分身必须与 participant 记录完全一致 */
    private function identityMatches(CanParticipant $participant, string $mode, ?string $personaId): bool
    {
        if ($participant->identity_mode !== $mode) {
            return false;
        }

        return $mode === CanParticipant::MODE_PERSONA
            ? $participant->persona_id === $personaId
            : $participant->persona_id === null;
    }

    /** 父罐可见性裁决已收口到 CanService::lockVisibleCan（与详情 / 共鸣 / Safety 解析同一实现） */
    private static function assertReplyTargetVisible(string $canId, string $replyToId, string $viewerId, SafetyFacadeInterface $safety): Comment
    {
        if (strlen($replyToId) !== 36 || !Uuid::isValid($replyToId)) {
            throw new BusinessException(ErrorCode::COMMENT_NOT_FOUND, '引用的评论不存在', 404);
        }
        $target = Comment::query()->scopes(['ofCan' => [$canId]])->whereKey($replyToId)->first();
        if ($target === null || $target->status !== Comment::STATUS_NORMAL) {
            throw new BusinessException(ErrorCode::COMMENT_NOT_FOUND, '引用的评论不存在', 404);
        }
        if ($target->author_user_id !== $viewerId && $safety->isMutuallyBlocked($viewerId, $target->author_user_id)) {
            throw new BusinessException(ErrorCode::COMMENT_NOT_FOUND, '引用的评论不存在', 404);
        }

        return $target;
    }

    /**
     * @throws JsonException
     */
    private static function encodeCursor(Comment $comment, string $canId): string
    {
        return KeysetCursor::encode($comment->created_at?->utc()->format('Y-m-d\TH:i:s.uP'), $comment->id, 'can:' . $canId);
    }
}
