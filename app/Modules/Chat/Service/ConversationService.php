<?php

declare(strict_types=1);

namespace app\Modules\Chat\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Can\Facade\CanChatFacadeInterface;
use app\Modules\Chat\Enum\ConversationFolder;
use app\Modules\Chat\Enum\ConversationPreferenceField;
use app\Modules\Chat\Model\Conversation;
use app\Modules\Chat\Model\ConversationMember;
use app\Modules\Chat\Model\FlashRequest;
use app\Modules\Chat\Model\Message;
use app\Modules\Chat\Presenter\ConversationPresenter;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use app\Modules\Safety\Facade\BlockHistory;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use app\support\KeysetCursor;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use JsonException;
use LogicException;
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
 *   keyset 游标绑定查询域（本人摘要 + 分区，防明文 UUID 入 base64），未读数与对端资料
 *   按页批量读，无逐会话 N+1；普通列表与置顶列表共用同一份成员联查基查询；
 * - 未读汇总与逐会话 unread_count（ConversationMember::unreadMessages）共用
 *   Message::applyUnreadPredicate 唯一谓词实现（对方发送、本人水位后、TEXT / IMAGE 白名单、
 *   未撤回），单条聚合查询一次算全量；
 * - 偏好设置（置顶 / 归档）在用户对锁内条件更新成员行：状态迁移收敛在 match 单点，
 *   重复置顶 / 归档零写入不刷新排序，归档清置顶、置顶清归档（互斥），仅实际变化才投递
 *   仅推本人的自端同步提醒，响应体由迁移结果直接给出（不提交后再读一遍成员行）。
 * 本服务无状态（不持连接），容器装配 singleton。
 */
final readonly class ConversationService
{
    public function __construct(
        private IdentityFacadeInterface $identity,
        private SafetyFacadeInterface $safety,
        private CanChatFacadeInterface $canChat,
        private ChatRealtimeService $realtime,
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

            // 创建与复用统一对端活跃复核：封禁 / 注销目标停止新增通信与入口复用，统一 404
            if (!$this->identity->isUserActive($locked->targetUserId)) {
                throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '会话不存在', 404);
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
     * 分区（$folder）：不带 folder 保持旧客户端既有契约（全部可见会话、原顺序与
     * chat:{digest} 游标域）；inbox 只返回非归档且非置顶项（chat:inbox:{digest}），
     * archive 只返回本人已归档项（chat:archive:{digest}）——游标域跨分区互传一律 400。
     *
     * @return array{items: list<array>, next_cursor: ?string}
     * @throws BusinessException 游标非法或跨用户复用 400（零结果页同样先校验游标）
     * @throws JsonException 游标编码失败（理论不可达，last_msg_at 恒为合法时间）
     */
    public function listForUser(string $viewerId, int $limit = 20, ?string $cursor = null, ?ConversationFolder $folder = null): array
    {
        $viewerId = strtolower($viewerId);
        $limit = min(max($limit, 1), 50);
        $scope = self::cursorScope($viewerId, match ($folder) {
            null => '',
            ConversationFolder::Inbox => ':inbox',
            ConversationFolder::Archive => ':archive',
        });

        $query = $this->memberJoinedQuery($viewerId);
        // 分区谓词只作用于本人成员行（置顶与归档互斥，不会同时出现）
        $query = match ($folder) {
            null => $query,
            ConversationFolder::Inbox => $query->whereNull('mine.pinned_at')->whereNull('mine.archived_at'),
            ConversationFolder::Archive => $query->whereNotNull('mine.archived_at'),
        };
        if ($cursor !== null) {
            // 游标绑定查询域（本人摘要 + 分区），跨用户 / 跨分区复用一律 400；
            // 解码在任何数据库查询之前完成，非法 / 跨域游标直接 400 免查库。
            // 范围下界 + keyset 行构造器元组比较（与 (last_msg_at < $since) OR (last_msg_at = $since AND id < $sinceId)
            // 严格等价）：整个条件下推排序索引扫描，命中 LIMIT 即止、零额外 Sort
            [$since, $sinceId] = KeysetCursor::decode($cursor, $scope);
            $query->where('conversations.last_msg_at', '<=', $since)
                ->whereRaw('(conversations.last_msg_at, conversations.id) < (?, ?)', [$since, $sinceId]);
        }
        // 任一方向拉黑的会话对双方隐藏：对端成员拉黑在库侧过滤（分页前完成，无空缺页）
        $query = $this->applyVisibleScope($query, $viewerId);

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
     * 置顶列表：仅返回可见（排除双向拉黑，分页前库侧过滤）且本人 pinned_at 非空的会话，
     * 按 (pinned_at DESC, conversation_id DESC) 倒序 keyset 分页（重复置顶不刷新排序，
     * 置顶时刻即稳定排序键），游标域绑定 chat:pinned:{digest}。$limit 由控制器严格收敛 1..50。
     *
     * @return array{items: list<array>, next_cursor: ?string}
     * @throws BusinessException 游标非法或跨用户复用 400
     * @throws JsonException 游标编码失败（理论不可达，pinned_at 恒为合法时间）
     */
    public function listPinned(string $viewerId, int $limit = 20, ?string $cursor = null): array
    {
        $viewerId = strtolower($viewerId);
        $scope = self::cursorScope($viewerId, ':pinned');

        $query = $this->memberJoinedQuery($viewerId)->whereNotNull('mine.pinned_at');
        if ($cursor !== null) {
            // 解码在任何数据库查询之前完成，非法 / 跨域游标直接 400 免查库；
            // 游标条件与排序完全对齐 idx_conversation_members_user_pinned (user_id, pinned_at DESC, conversation_id DESC)：
            // 范围下界 + keyset 行构造器元组比较（与 (pinned_at < $since) OR (pinned_at = $since AND conversation_id < $sinceId)
            // 严格等价）：整个条件下推部分索引、按索引序扫描命中 LIMIT 即止、零额外 Sort
            [$since, $sinceId] = KeysetCursor::decode($cursor, $scope);
            $query->where('mine.pinned_at', '<=', $since)
                ->whereRaw('(mine.pinned_at, mine.conversation_id) < (?, ?)', [$since, $sinceId]);
        }
        // 拉黑对端在分页前排除（无空缺页）
        $query = $this->applyVisibleScope($query, $viewerId);

        $rows = $query->addSelect('conversations.*', 'mine.pinned_at as mine_pinned_at')
            ->orderByDesc('mine.pinned_at')
            ->orderByDesc('mine.conversation_id')
            ->limit($limit + 1)
            ->get();
        $hasMore = $rows->count() > $limit;
        /** @var \Illuminate\Database\Eloquent\Collection<int, Conversation> $page */
        $page = $rows->take($limit);

        return [
            'items' => $this->renderConversations($page, $viewerId),
            // 游标行取置顶时刻（排序键本身），与活动列表游标域互不相通
            'next_cursor' => $hasMore ? self::encodePinnedCursor($page->last(), $scope) : null,
        ];
    }

    /**
     * 未读汇总：total / unread_conversations / archived_unread（后者是前者子集）。
     * 与逐会话 unread_count（ConversationMember::unreadMessages）共用 Message::applyUnreadPredicate
     * 唯一谓词实现：本人成员行 × 对端成员行 join（排除双向拉黑），对方发送、seq 大于本人水位、
     * TEXT / IMAGE 白名单、未撤回；单条聚合查询一次算全量（无逐会话循环、
     * 禁止 last_seq - last_read_seq 口径）；对端注销的会话按列表既有约定保持可见照常计数；
     * 与 M6 互动通知未读完全独立。
     *
     * @return array{total: int, unread_conversations: int, archived_unread: int}
     */
    public function unreadSummary(string $viewerId): array
    {
        $viewerId = strtolower($viewerId);
        $query = Message::applyUnreadPredicate(
            Message::query()
                ->whereNotExists(FlashRequest::query()->whereColumn('flash_requests.conversation_id', 'messages.conversation_id'))
                ->join('conversation_members as mine', static fn ($join) => $join
                    ->on('mine.conversation_id', '=', 'messages.conversation_id')
                    ->where('mine.user_id', '=', $viewerId))
                ->join('conversation_members as peer', static fn ($join) => $join
                    ->on('peer.conversation_id', '=', 'messages.conversation_id')
                    ->where('peer.user_id', '!=', $viewerId)),
            'mine',
        );
        // 拉黑对端的会话整体隐藏（与列表同一份真值过滤），未读一并排除
        $blockedPeers = $this->safety->getMutuallyBlockedUserIds($viewerId);
        if ($blockedPeers !== []) {
            $query->whereNotIn('peer.user_id', $blockedPeers);
        }

        $row = $query->selectRaw('count(*) as total, count(distinct messages.conversation_id) as conversations, count(*) filter (where mine.archived_at is not null) as archived')
            ->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'unread_conversations' => (int) ($row->conversations ?? 0),
            'archived_unread' => (int) ($row->archived ?? 0),
        ];
    }

    /**
     * 设置本人会话偏好（置顶 / 归档，每次一个字段）：用户对锁内复核成员资格与双向拉黑
     * （非成员 / 不存在 / 拉黑统一 404）后按锁内成员行当前状态裁决迁移：无变化零写入
     * 直接返回原状态（重复置顶不刷新 pinned_at 排序，取消不恢复旧状态）；有变化时目标
     * 时间只算一次，载荷与最终状态单点构造——置顶清归档、归档清置顶（互斥），取消归档
     * 不恢复历史置顶。仅在状态实际变化时投递仅推本人其他设备的自端同步提醒
     * （绝不向对端发送设置变更），且绝不写 conversations 的活动时间。
     * 200 响应体由迁移结果给出（不提交后再读一遍成员行），与 05-chat.md 定稿一致。
     * 禁言仍允许整理自己既有会话（发言资格不在此路径）。
     *
     * @return array{pinned: bool, pinned_at: ?string, archived: bool, archived_at: ?string} 本人最终偏好状态
     * @throws BusinessException 非成员 / 已拉黑 / 不存在 404
     * @noinspection PhpDocMissingThrowsInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。
     */
    public function updatePreference(string $userId, string $conversationId, ConversationPreferenceField $field, bool $value): array
    {
        $userId = strtolower($userId);
        $membership = $this->locateMembership($userId, $conversationId);
        $peerId = $membership->peer->user_id;
        $conversationId = $membership->member->conversation_id;

        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        [$pinnedAt, $archivedAt] = DB::transaction(function () use ($userId, $peerId, $conversationId, $field, $value): array {
            $this->safety->lockUserPair($userId, $peerId);
            // 锁内复核成员资格与双向拉黑（PG 真值）：非成员 / 不存在 / 拉黑统一 404
            $member = ConversationMember::query()
                ->scopes(['ofConversation' => [$conversationId], 'ofUser' => [$userId]])
                ->first()
                ?? throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '会话不存在', 404);
            if ($this->safety->isMutuallyBlocked($userId, $peerId)) {
                throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '会话不存在', 404);
            }

            if (Conversation::query()->whereKey($conversationId)->where('source_type', 'FLASH_MATCH')->exists()) {
                throw new BusinessException(ErrorCode::INVALID_PARAM, '闪聊不支持置顶或归档', 400);
            }

            // 先从锁内成员行读当前偏好状态，按字段与目标值裁决是否变化
            $pinnedAt = $member->pinned_at;
            $archivedAt = $member->archived_at;
            $changed = match ($field) {
                ConversationPreferenceField::Pinned => ($pinnedAt !== null) !== $value,
                ConversationPreferenceField::Archived => ($archivedAt !== null) !== $value,
            };
            if (!$changed) {
                // 无变化零写入：重复置顶不刷新排序，取消不恢复旧状态，也不投递提醒；
                // 直接返回锁内读到的当前状态（不提交后再查一遍）
                return [$pinnedAt, $archivedAt];
            }

            // 有变化：目标时间只算一次；写入载荷与最终状态单点构造（互斥：置顶清归档、
            // 归档清置顶；取消操作只清本字段，取消归档不恢复历史置顶）。查询构造器绑定
            // 时间用带微秒偏移的 ISO 字符串避免 grammar 截断到秒，响应体用同一时刻的
            // Carbon 值，与落库值一致
            $now = CarbonImmutable::now();
            $nowBinding = $now->format('Y-m-d\TH:i:s.uP');
            [$payload, $nextPinnedAt, $nextArchivedAt] = match ($field) {
                ConversationPreferenceField::Pinned => $value
                    ? [['pinned_at' => $nowBinding, 'archived_at' => null], $now, null]
                    : [['pinned_at' => null], null, $archivedAt],
                ConversationPreferenceField::Archived => $value
                    ? [['archived_at' => $nowBinding, 'pinned_at' => null], null, $now]
                    : [['archived_at' => null], $pinnedAt, null],
            };
            ConversationMember::query()
                ->scopes(['ofConversation' => [$conversationId], 'ofUser' => [$userId]])
                ->update($payload);

            // 设置实际变化：仅提醒本人其他设备刷新（绝不向对端发送个人设置变更）
            $this->realtime->dispatch(ChatRealtimeService::EVENT_SELF_SYNC_REQUIRED, $conversationId, targetUserId: $userId);

            return [$nextPinnedAt, $nextArchivedAt];
        });

        return [
            'pinned' => $pinnedAt !== null,
            'pinned_at' => $pinnedAt?->utc()->toIso8601String(),
            'archived' => $archivedAt !== null,
            'archived_at' => $archivedAt?->utc()->toIso8601String(),
        ];
    }

    public function changeClosure(string $userId, string $id, int $version, string $action): array
    {
        $membership = $this->locateMembership($userId, $id);
        $peerId = $membership->peer->user_id;

        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        return DB::transaction(function () use ($userId, $peerId, $id, $version, $action): array {
            $this->safety->lockUserPair($userId, $peerId);
            $row = Conversation::query()->whereKey($id)->lockForUpdate()->first();
            if (!$row || $row->source_type === Conversation::SOURCE_FLASH_MATCH
                || $this->safety->isMutuallyBlocked($userId, $peerId)
                || ($action === 'reopen' && !$this->identity->isUserActive($peerId))) {
                throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '会话不存在', 404);
            }
            if ($version !== $row->close_version) {
                if ($action === 'close' && $row->closed_at !== null && $version === $row->close_version - 1) {
                    return ConversationPresenter::closure($row, $userId);
                }
                throw new BusinessException(ErrorCode::SEQ_CONFLICT, '会话版本已变化，请刷新', 409);
            }
            if ($action === 'close' && $row->closed_at === null) {
                $row->closed_at = CarbonImmutable::now();
                ++$row->close_version;
            } elseif ($action === 'reopen' && $row->closed_at !== null) {
                $revision = BlockHistory::current($userId, $peerId);
                if ($row->reopen_requested_by === $peerId && $row->reopen_revision === $revision) {
                    $row->closed_at = null;
                    $row->reopen_requested_by = null;
                    ++$row->close_version;
                } else {
                    $row->reopen_requested_by = $userId;
                    $row->reopen_revision = $revision;
                }
            } elseif ($action === 'withdraw' && $row->reopen_requested_by === $userId) {
                $row->reopen_requested_by = null;
                ++$row->close_version;
            }
            if ($row->reopen_requested_by === null) {
                $row->reopen_revision = null;
            }
            if ($row->isDirty()) {
                $row->save();
                foreach ([$userId, $peerId] as $target) {
                    $this->realtime->dispatch(ChatRealtimeService::EVENT_SELF_SYNC_REQUIRED, $row->id, targetUserId: $target);
                }
            }

            return ConversationPresenter::closure($row, $userId);
        });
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
        $members = ConversationMember::query()->where('conversation_members.conversation_id', $conversationId)
            ->join('conversations', 'conversations.id', '=', 'conversation_members.conversation_id')
            ->get(['conversation_members.*', 'conversations.source_type'])->keyBy('user_id');
        $member = $members->get($userId)
            ?? throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '会话不存在', 404);
        // 按成员行的 user_id 属性过滤取对端：Eloquent except() 按模型主键重建字典
        // （本模型 primaryKey 为 null，双方会并成同一键），不可用
        $peer = $members->first(static fn (ConversationMember $candidate): bool => $candidate->user_id !== $userId)
            ?? throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '会话不存在', 404);

        if ($member->source_type === Conversation::SOURCE_FLASH_MATCH && !FlashService::alive($conversationId)) {
            throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '闪聊已结束', 404);
        }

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

    /**
     * 分区游标域统一构造（与 05-chat.md 契约一一对应）：chat[:inbox|:archive|:pinned]:{digest}。
     * $partition 传空串即旧客户端全量域（旧游标兼容），传 :inbox / :archive / :pinned 即分区域；
     * 各域互不相通，跨域复用由 KeysetCursor::decode 一律 400。
     */
    private static function cursorScope(string $viewerId, string $partition = ''): string
    {
        return 'chat' . $partition . ':' . self::viewerDigest($viewerId);
    }

    /**
     * 列表基查询（普通列表 / 置顶列表公共成员联查）：conversations × 本人成员行 × 对端成员行
     * 一次 join；分区谓词 / 游标 / 排序与拉黑过滤由调用方按各自契约追加。
     */
    private function memberJoinedQuery(string $viewerId): Builder
    {
        return Conversation::query()->where('conversations.source_type', '!=', Conversation::SOURCE_FLASH_MATCH)
            ->join('conversation_members as mine', static fn ($join) => $join
                ->on('mine.conversation_id', '=', 'conversations.id')
                ->where('mine.user_id', '=', $viewerId))
            ->join('conversation_members as peer', static fn ($join) => $join
                ->on('peer.conversation_id', '=', 'conversations.id')
                ->where('peer.user_id', '!=', $viewerId));
    }

    /**
     * 可见范围（列表 / 置顶列表共用）：任一方向拉黑的会话对双方隐藏，
     * 对端成员拉黑在库侧过滤（分页前完成，无空缺页）。
     */
    private function applyVisibleScope(Builder $query, string $viewerId): Builder
    {
        $blockedPeers = $this->safety->getMutuallyBlockedUserIds($viewerId);
        if ($blockedPeers !== []) {
            $query->whereNotIn('peer.user_id', $blockedPeers);
        }

        return $query;
    }

    /** @throws JsonException */
    private static function encodeCursor(Conversation $conversation, string $scope): string
    {
        return KeysetCursor::encode($conversation->last_msg_at?->utc()->format('Y-m-d\TH:i:s.uP'), $conversation->id, $scope);
    }

    /** @throws JsonException */
    private static function encodePinnedCursor(Conversation $conversation, string $scope): string
    {
        // 置顶游标键取本人成员行的 pinned_at（置顶列表的排序键），由 listPinned 联查带回
        $pinnedAt = $conversation->getAttribute('mine_pinned_at')
            ?? throw new LogicException("会话 $conversation->id 缺失置顶游标键");
        $moment = $pinnedAt instanceof CarbonImmutable ? $pinnedAt : CarbonImmutable::parse((string) $pinnedAt);

        return KeysetCursor::encode($moment->utc()->format('Y-m-d\TH:i:s.uP'), $conversation->id, $scope);
    }
}
