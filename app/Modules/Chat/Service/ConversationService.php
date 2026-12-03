<?php

declare(strict_types=1);

namespace app\Modules\Chat\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Can\Facade\CanChatFacadeInterface;
use app\Modules\Chat\Model\Conversation;
use app\Modules\Chat\Model\ConversationMember;
use app\Modules\Chat\Presenter\ConversationPresenter;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use app\support\KeysetCursor;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use JsonException;
use Ramsey\Uuid\Uuid;

/**
 * 会话：从罐头 / 评论发起私聊（幂等建聊）与按最近活动的 keyset 列表。
 *
 * 并发约定（锁协议：用户对咨询锁 → 发起方 users/personas 行锁 → cans 持锁读 → 写会话与成员）：
 * - 建聊在单个 PG 事务内先取 Safety 用户对咨询锁（与拉黑 / 解除拉黑共用，串行同一对用户），
 *   随即锁发起方用户行校验建聊资格（与评论写路径同序 users → personas → cans，
 *   严防先拿父罐行锁再等用户行锁的交叉死锁），之后才经 CanChatFacade::lockChatTarget
 *   持锁复核来源，并确认重新解析出的作者就是已加锁的对端；
 * - 事务外的预解析只为 404 / 自聊的前置裁决与用户对锁键（只取锁键与稳定标识）；
 *   from-content 一律按来源当前可见性裁决，来源隐藏 / 删除即 404——已建会话的
 *   继续访问走列表与消息端点，不提供隐藏来源的复用回退；
 * - 授权复核一律查 Safety PG 真值（任一方向拉黑统一 404）；
 * - 列表读：本人域与对端域一次 join 完成库侧过滤（拉黑对端在分页前排除），
 *   keyset 游标绑定查询域（本人摘要，防明文 UUID 入 base64），未读数与对端资料
 *   按页批量读，无逐会话 N+1。
 * 本服务无状态（不持连接），容器装配 singleton。
 */
final readonly class ConversationService
{
    public function __construct(
        private IdentityFacadeInterface $identity,
        private SafetyFacadeInterface $safety,
        private CanChatFacadeInterface $canChat,
    ) {
    }

    /**
     * 从罐头 / 评论发起私聊：新建 201，同来源同身份复用 200。
     *
     * @return array{view: array, created: bool}
     * @throws BusinessException 目标不可发起 404 / 自聊 400 / 拉黑或对端不活跃 404 /
     *                          建聊资格（禁言 / 封禁 / 分身归属）403 或 404 / 换初始身份 409
     * @noinspection PhpDocMissingThrowsInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。
     */
    public function fromContent(string $userId, string $sourceType, string $sourceId, string $mode, ?string $personaId): array
    {
        $userId = strtolower($userId);
        $personaId = $personaId === null ? null : strtolower($personaId);
        $sourceId = strtolower($sourceId);

        // 事务外预解析：来源按当前可见性裁决，不可发起统一 404；自聊 400（用户对锁键需要目标先行）
        $target = $this->canChat->resolveChatTarget($sourceType, $sourceId, $userId)
            ?? throw new BusinessException(ErrorCode::NOT_FOUND, '目标不存在或不可发起', 404);
        if ($target->targetUserId === $userId) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '不能与自己的内容发起会话', 400);
        }

        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        [$conversation, $created] = DB::transaction(function () use ($userId, $sourceType, $sourceId, $mode, $personaId, $target): array {
            // 锁协议：用户对咨询锁 → 发起方 users/personas（与评论写路径同序，杜绝与父罐行锁交叉死锁）
            $this->safety->lockUserPair($userId, $target->targetUserId);
            // 建聊入口（新建与复用同口径）：锁本人用户行校验禁言 / 封禁 / 分身归属
            $this->identity->assertAuthorAllowedForWrite($userId, $mode, $personaId);

            // 拿锁后复核来源（父罐持锁读 / 评论 NORMAL / 作者关系）；作者必须是已加锁的对端
            $locked = $this->canChat->lockChatTarget($sourceType, $sourceId, $userId)
                ?? throw new BusinessException(ErrorCode::NOT_FOUND, '目标不存在或不可发起', 404);
            if ($locked->targetUserId !== $target->targetUserId) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '目标不存在或不可发起', 404);
            }
            // 授权查 PG 真值：任一方向拉黑 → 与不存在同口径 404
            if ($this->safety->isMutuallyBlocked($userId, $locked->targetUserId)) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '目标不存在或不可发起', 404);
            }

            $pairKey = self::pairKey($locked->sourceType, $locked->sourceId, $userId, $locked->targetUserId);
            $existing = Conversation::query()->where('pair_key', $pairKey)->first();
            if ($existing !== null) {
                // 重复建聊同身份复用；换初始身份 409（对端身份锁定在 can_participants，不会漂移）
                $member = ConversationMember::query()->scopes(['ofConversation' => [$existing->id], 'ofUser' => [$userId]])->first()
                    ?? throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '会话不存在', 404);
                if (!self::identityMatches($member, $mode, $personaId)) {
                    throw new BusinessException(ErrorCode::CONVERSATION_IDENTITY_LOCKED, '本会话身份已锁定，与初始身份不一致', 409);
                }

                return [$existing, false];
            }

            // 创建：封禁 / 注销目标停止新增通信
            if (!$this->identity->isUserActive($locked->targetUserId)) {
                throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '会话不存在', 404);
            }

            $now = CarbonImmutable::now();
            $conversation = Conversation::query()->create([
                'id' => UuidV7::generate(),
                'source_type' => $locked->sourceType,
                'source_id' => $locked->sourceId,
                'pair_key' => $pairKey,
                'last_seq' => 0,
                'last_msg_preview' => null,
                // 创建时刻即最近活动：末条时间随消息写入同事务推进
                'last_msg_at' => $now,
                'status' => Conversation::STATUS_ACTIVE,
                'created_at' => $now,
            ]);
            foreach (
                [
                    [$userId, $mode, $personaId],
                    [$locked->targetUserId, $locked->initialMode, $locked->personaId],
                ] as [$memberUserId, $memberMode, $memberPersonaId]
            ) {
                ConversationMember::query()->create([
                    'conversation_id' => $conversation->id,
                    'user_id' => $memberUserId,
                    'initial_mode' => $memberMode,
                    'persona_id' => $memberMode === ConversationMember::MODE_PERSONA ? $memberPersonaId : null,
                    // REAL 从创建起可见且无系统亮相消息；PERSONA 初始脱敏、仅本人可不可逆亮相
                    'identity_revealed' => $memberMode === ConversationMember::MODE_REAL,
                    'revealed_at' => $memberMode === ConversationMember::MODE_REAL ? $now : null,
                    'last_read_seq' => 0,
                ]);
            }

            return [$conversation, true];
        });

        // 渲染在事务提交后执行，不占用事务内时长；直接复用已持有的会话行对象
        $view = $this->renderConversations(Collection::make([$conversation]), $userId)[0];

        return ['view' => $view, 'created' => $created];
    }

    /**
     * 会话列表：按最近活动（last_msg_at DESC, id DESC）keyset 分页，默认 20、最大 50。
     * 本人域与对端域一次 join 在库侧过滤（含拉黑对端排除），再取 limit+1，无空缺页。
     *
     * @return array{items: list<array>, next_cursor: ?string}
     * @throws BusinessException 游标非法或跨用户复用 400（零结果页同样先校验游标）
     * @throws JsonException 游标编码失败（理论不可达，last_msg_at 恒为合法时间）
     */
    public function listForUser(string $viewerId, int $limit = 20, ?string $cursor = null): array
    {
        $viewerId = strtolower($viewerId);
        $limit = min(max($limit, 1), 50);
        $scope = 'chat:' . self::viewerDigest($viewerId);

        $query = Conversation::query()
            ->join('conversation_members as mine', static fn ($join) => $join
                ->on('mine.conversation_id', '=', 'conversations.id')
                ->where('mine.user_id', '=', $viewerId))
            ->join('conversation_members as peer', static fn ($join) => $join
                ->on('peer.conversation_id', '=', 'conversations.id')
                ->where('peer.user_id', '!=', $viewerId));
        // 任一方向拉黑的会话对双方隐藏：对端成员拉黑在库侧过滤（分页前完成，无空缺页）
        $blockedPeers = $this->safety->getMutuallyBlockedUserIds($viewerId);
        if ($blockedPeers !== []) {
            $query->whereNotIn('peer.user_id', $blockedPeers);
        }
        if ($cursor !== null) {
            // 游标绑定查询域（本人摘要），跨用户复用一律 400
            [$since, $sinceId] = KeysetCursor::decode($cursor, $scope);
            $query->where(static function ($q) use ($since, $sinceId): void {
                $q->where('conversations.last_msg_at', '<', $since)
                    ->orWhere(static fn ($inner) => $inner
                        ->where('conversations.last_msg_at', $since)
                        ->where('conversations.id', '<', $sinceId));
            });
        }

        // keyset 翻页需要 (last_msg_at, id) 双列稳定排序；limit+1 判断下一页
        $rows = $query->addSelect('conversations.*')
            ->orderByDesc('conversations.last_msg_at')
            ->orderByDesc('conversations.id')
            ->limit($limit + 1)
            ->get();
        $hasMore = $rows->count() > $limit;
        /** @var \Illuminate\Database\Eloquent\Collection<int, Conversation> $page */
        $page = $rows->take($limit);

        return [
            'items' => $this->renderConversations($page, $viewerId),
            // 游标行取自库侧过滤后的整页（全部可见），保证翻页无缺口
            'next_cursor' => $hasMore ? self::encodeCursor($page->last(), $scope) : null,
        ];
    }

    /**
     * 双人会话的成员视角定位：非法 UUID / 非成员 / 会话不存在 / 成员不变式破坏统一 404
     * （会话 ID 在任何 PostgreSQL 查询前先做形状校验，杜绝非法 UUID 的 22P02 500）。
     * 双方成员一次读出（双人会话 ≤ 2 行，本人成员域索引驱动）；供消息端点在
     * 用户对锁内外复用（成员身份列创建后不可变，预读行可直接用于锁内复核）。
     *
     * @throws BusinessException 404 CONVERSATION_NOT_FOUND
     */
    public function locateMembership(string $userId, string $conversationId): ConversationMembership
    {
        $userId = strtolower($userId);
        $conversationId = strtolower($conversationId);
        if (strlen($conversationId) !== 36 || !Uuid::isValid($conversationId)) {
            throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '会话不存在', 404);
        }
        /** @var \Illuminate\Database\Eloquent\Collection<string, ConversationMember> $members */
        $members = ConversationMember::query()->scopes(['ofConversation' => [$conversationId]])->get()->keyBy('user_id');
        $member = $members->get($userId)
            ?? throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '会话不存在', 404);
        // 按成员行的 user_id 属性过滤取对端：Eloquent except() 按模型主键重建字典
        // （本模型 primaryKey 为 null，双方会并成同一键），不可用
        $peer = $members->first(static fn (ConversationMember $candidate): bool => $candidate->user_id !== $userId)
            ?? throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '会话不存在', 404);

        return new ConversationMembership($member, $peer);
    }

    /**
     * 渲染一批会话视图：本人成员行（含未读数 withCount）与对端成员行各一次按页批量读。
     * 只在事务提交后调用；空页（无会话或游标尽头）返回空数组。
     *
     * @param Collection<int, Conversation> $rows 会话页
     * @return list<array>
     */
    private function renderConversations(Collection $rows, string $viewerId): array
    {
        if ($rows->isEmpty()) {
            return [];
        }
        $conversationIds = $rows->pluck('id')->all();

        $mineRows = ConversationMember::query()
            ->scopes(['ofUser' => [$viewerId]])
            ->whereIn('conversation_id', $conversationIds)
            ->withCount('unreadMessages')
            ->get()
            ->keyBy(static fn (ConversationMember $member): string => $member->conversation_id);
        $peerRows = ConversationMember::query()
            ->whereIn('conversation_id', $conversationIds)
            ->where('user_id', '!=', $viewerId)
            ->get()
            ->keyBy(static fn (ConversationMember $member): string => $member->conversation_id);

        return ConversationPresenter::renderMany($rows, $mineRows->all(), $peerRows->all(), $this->identity);
    }

    /** 初始身份一致：模式与分身与成员记录完全一致（REAL 必无分身） */
    private static function identityMatches(ConversationMember $member, string $mode, ?string $personaId): bool
    {
        if ($member->initial_mode !== $mode) {
            return false;
        }

        return $mode === ConversationMember::MODE_PERSONA
            ? $member->persona_id === $personaId
            : $member->persona_id === null;
    }

    /** 来源类型 + 来源 ID + 排序后的真实双方：不同来源独立，同来源同对用户唯一 */
    private static function pairKey(string $sourceType, string $sourceId, string $userA, string $userB): string
    {
        [$min, $max] = strcasecmp($userA, $userB) <= 0 ? [$userA, $userB] : [$userB, $userA];

        return "$sourceType:$sourceId:$min|$max";
    }

    /** 游标查询域：登录者 UUID 的摘要（避免 base64 游标携带明文 UUID） */
    private static function viewerDigest(string $viewerId): string
    {
        return substr(hash('sha256', $viewerId), 0, 16);
    }

    /** @throws JsonException */
    private static function encodeCursor(Conversation $conversation, string $scope): string
    {
        return KeysetCursor::encode($conversation->last_msg_at?->utc()->format('Y-m-d\TH:i:s.uP'), $conversation->id, $scope);
    }
}
