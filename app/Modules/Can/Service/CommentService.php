<?php

declare(strict_types=1);

namespace app\Modules\Can\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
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
use Illuminate\Support\Facades\DB;
use JsonException;
use Ramsey\Uuid\Uuid;
use Webman\Event\Event;

/**
 * 评论：单帖身份锁定下的楼层发言、旧→新 keyset 分页与出站白名单。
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
