<?php

declare(strict_types=1);

namespace app\Modules\Chat\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Chat\Model\Conversation;
use app\Modules\Chat\Model\ConversationMember;
use app\Modules\Chat\Model\Message;
use app\Modules\Chat\Presenter\MessagePresenter;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use app\Modules\Media\Facade\MediaFacade;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;
use Throwable;
use Webman\Event\Event;

/**
 * 消息：seq 可靠同步（幂等发送 / 增量拉取 / 已读水位）、单向亮真身与消息撤回。
 *
 * 并发约定（锁协议：用户对咨询锁 → users/personas 行锁 → conversations 行 UPDATE → messages）：
 * - 写路径（发送 / 亮相 / 撤回）在单个 PG 事务内先取 Safety 用户对咨询锁（与拉黑协议共用），
 *   复核拉黑与对端资格（PG 真值）；本人成员行联查会话 last_seq 一次读出，之后经
 *   appendMessage 以 Eloquent UPDATE 推进水位（UPDATE 自身持会话行锁）并插入消息——
 *   每会话唯一 seq 写入口在用户对锁内串行；消息、成员状态、预览与 seq 同事务写入，
 *   任一失败整体回滚；
 * - 亮相以条件 UPDATE 的受影响行数作为唯一成功门（锁内状态裁决，重复亮相零写入），
 *   只在成功推进一行后才分配 seq 与插入 SYSTEM_REVEAL，全部同一事务；
 * - 发送按锁内当前亮相状态裁决发言模式：已亮相（含 REAL 成员）以真身发言，
 *   未亮相以初始分身发言（软删分身经资格校验拒绝）；
 * - 幂等先查再分配 seq：用户对锁内串行，同一 client_msg_id 同正文 200 原序号、
 *   不同正文 409，唯一约束只作不变式兜底；命中已撤回消息重放统一 409（不返回原正文，
 *   禁止按新消息复活——现有同键重放规则的唯一例外）；
 * - 撤回在用户对锁内复核原消息作者、类型与窗口：已撤回原样返回同一 {target_seq, recall_seq}
 *   （不推进 seq 不再提醒），首次撤回经 appendMessage 分配控制 seq 写 SYSTEM_RECALL 并同事务
 *   标记原行（recalled_at / recall_seq 成对、body 清空为 {} 不泄露原文）、推进预览
 *   「撤回了一条消息」（不清空双方归档）；新撤回写受 chat.recall_enabled 开关门禁
 *   （上线前默认 false，回退先关新写入保留读端；本人已撤回重试幂等不受开关影响）；
 * - 已读只需用户对锁保护关系，轻量读 last_seq 做未来水位裁决，条件更新推进单行水位；
 *   水位实际推进后仅向本人其他设备投递自端同步提醒（绝不通知对端泄露已读行为）；
 * - 新发有效消息与首次亮相在原事务锁内解除双方归档（幂等重放 / 重复亮相 / 已读 / 撤回均不解除）；
 *   首次亮相对端收 PEER_REVEALED、本人同时收 SELF_SYNC_REQUIRED（重复亮相零写入无事件）；
 * - 读路径无锁：拉黑判定查 PG 真值，已拉黑会话对双方隐藏（统一 404）；
 * - 敏感词初筛（纯 CPU DFA）与请求解析在事务前；渲染、Redis 投递、实时 HTTP 全部在事务后；
 * - 实时提醒经 ChatRealtimeService::dispatch（DB::afterCommit 投递 chat-realtime 队列，
 *   同步回环推送 HTTP 隔离出业务 Worker，不做发送前频道查询），WS 或 consumer_fast 关闭时
 *   不投递避免积压；投递失败只影响提醒，HTTP after_seq 仍可补齐。
 * 本服务无状态（不持连接），容器装配 singleton。
 */
final readonly class MessageService
{
    /** 列表预览的必要截断：最长保留 120 个字符，避免把整条正文塞进会话列表 */
    private const int PREVIEW_MAX_CHARS = 120;

    /** SYSTEM_REVEAL 的固定预览文案（对双方一致，不区分视角） */
    private const string REVEAL_PREVIEW = '亮出了真身';

    /** SYSTEM_RECALL 的固定预览文案：撤回作为最新活动让会话上浮 */
    private const string RECALL_PREVIEW = '撤回了一条消息';

    /** 撤回窗口（秒，自服务端创建时间起）；构造函数经 parseRecallWindowSeconds 唯一严格校验 */
    private int $recallWindowSeconds;

    /** 撤回写开关（上线前默认 false：原文留存与举报政策待确认）；构造函数经 parseRecallEnabled 唯一严格校验 */
    private bool $recallEnabled;

    public function __construct(
        private IdentityFacadeInterface $identity,
        private SafetyFacadeInterface $safety,
        private ConversationService $conversations,
        private ChatRealtimeService $realtime,
        mixed $recallWindowSeconds,
        mixed $recallEnabled,
    ) {
        // 配置校验收敛在构造唯一入口（对齐 M8-07）：调用方直接传原始 config 值，非法即启动期失败
        $this->recallWindowSeconds = self::parseRecallWindowSeconds($recallWindowSeconds);
        $this->recallEnabled = self::parseRecallEnabled($recallEnabled);
    }

    /**
     * 撤回窗口配置的严格解析（仅构造函数调用）：仅接受正整数，
     * 禁止布尔 / 数字字符串 / 浮点 / 非正值隐式放行。
     *
     * @throws InvalidArgumentException 配置非法时（启动期即失败，不带病运行）
     */
    private static function parseRecallWindowSeconds(mixed $raw): int
    {
        if (!is_int($raw) || $raw <= 0) {
            throw new InvalidArgumentException('chat.recall_window_seconds 必须是正整数');
        }

        return $raw;
    }

    /**
     * 撤回写开关的严格解析（仅构造函数调用）：仅接受布尔值，
     * 禁止数字 / 数字字符串 / null 隐式放行。
     *
     * @throws InvalidArgumentException 配置非法时（启动期即失败，不带病运行）
     */
    private static function parseRecallEnabled(mixed $raw): bool
    {
        if (!is_bool($raw)) {
            throw new InvalidArgumentException('chat.recall_enabled 必须是布尔值');
        }

        return $raw;
    }

    public function media(string $user, string $id, int $seq): array
    {
        $membership = $this->conversations->locateMembership($user, $id);
        if ($this->safety->isMutuallyBlocked($user, $membership->peer->user_id)) {
            throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '', 404);
        }
        $msg = Message::query()->where('conversation_id', $id)->where('seq', $seq)
            ->whereIn('msg_type', [Message::TYPE_IMAGE, Message::TYPE_VOICE])->whereNull('recalled_at')->first()
            ?? throw new BusinessException(ErrorCode::NOT_FOUND, '', 404);

        return MediaFacade::access($msg->body['media_id'], 'CHAT_' . $msg->msg_type, $id);
    }

    /**
     * 发送文本消息：首发 201，幂等重放 200 原序号。
     *
     * @return array{view: array, created: bool}
     * @throws BusinessException 敏感词 400 / 会话隐藏或不存在 404 / 发言资格 403 或 404 /
     *                          client_msg_id 冲突 409
     * @noinspection PhpDocMissingThrowsInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。
     */
    public function sendText(string $userId, string $conversationId, string $clientMsgId, string $text): array
    {
        return $this->send($userId, $conversationId, $clientMsgId, Message::TYPE_TEXT, $text);
    }

    public function send(string $userId, string $conversationId, string $clientMsgId, string $type, string $value): array
    {
        if ($type === Message::TYPE_TEXT) {
            $this->safety->assertTextSafe($value);
        }
        $userId = strtolower($userId);
        $membership = $this->conversations->locateMembership($userId, $conversationId);
        $peerId = $membership->peer->user_id;
        $preview = match ($type) {
            Message::TYPE_TEXT => mb_substr($value, 0, self::PREVIEW_MAX_CHARS),
            Message::TYPE_IMAGE => '[图片]',
            Message::TYPE_VOICE => '[语音]',
        };

        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        [$message, $created] = DB::transaction(function () use ($userId, $membership, $peerId, $clientMsgId, $type, $value, $preview): array {
            $this->safety->lockUserPair($userId, $peerId);
            // 拉黑 / 对端资格复核（PG 真值）：拉黑会话对双方隐藏；封禁 / 注销目标停止新增通信
            if ($this->safety->isMutuallyBlocked($userId, $peerId)
                || !$this->identity->isUserActive($peerId)) {
                throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '会话不存在', 404);
            }

            // 幂等先查再分配 seq（用户对锁内串行，无并发同键插入窗口）；重放无需资格复核
            $replayed = Message::query()
                ->scopes(['inConversation' => [$membership->member->conversation_id]])
                ->where('sender_user_id', $userId)
                ->where('client_msg_id', $clientMsgId)
                ->first();
            if ($replayed !== null) {
                // 已撤回消息的旧 client_msg_id 重放统一 409：不返回原正文，禁止按新消息复活
                if ($replayed->recalled_at !== null) {
                    throw new BusinessException(ErrorCode::SEQ_CONFLICT, 'client_msg_id 已被撤回消息占用', 409);
                }
                if ($replayed->msg_type === $type && $replayed->body[$type === Message::TYPE_TEXT ? 'text' : 'media_id'] === $value) {
                    return [$replayed, false];
                }
                throw new BusinessException(ErrorCode::SEQ_CONFLICT, 'client_msg_id 已被不同内容占用', 409);
            }

            // 本人成员当前状态与会话 last_seq 一并读出（成员行联查，替代独立的会话 SELECT FOR UPDATE）
            $member = $this->memberWithLastSeq($membership->member->conversation_id, $userId);
            if ($member->closed_at !== null) {
                throw new BusinessException(ErrorCode::CONVERSATION_CLOSED, '会话已关闭', 409);
            }
            // 发言资格按锁内当前亮相状态裁决：已亮相（含 REAL 成员）以真身发言；
            // 未亮相以初始分身发言（软删分身被资格校验拒绝，历史保留）
            [$mode, $personaId] = $member->identity_revealed
                ? [ConversationMember::MODE_REAL, null]
                : [$member->initial_mode, $member->persona_id];
            $this->identity->assertAuthorAllowedForWrite($userId, $mode, $personaId);

            if ($member->source_type === Conversation::SOURCE_FLASH_MATCH
                && ($type !== Message::TYPE_TEXT || !FlashService::alive($member->conversation_id, false))) {
                throw new BusinessException(ErrorCode::CONVERSATION_CLOSED, '闪聊不可发送此消息', 409);
            }
            $message = $this->appendMessage(
                (int) $member->last_seq,
                $membership->member->conversation_id,
                $userId,
                $type,
                $type === Message::TYPE_TEXT ? ['text' => $value]
                    : MediaFacade::bind($userId, 'CHAT_' . $type, $value, $membership->member->conversation_id),
                $clientMsgId,
                $preview,
                $member->source_type === Conversation::SOURCE_FLASH_MATCH,
            );
            // 新发有效消息解除双方归档（幂等重放不经过此处；不改任何一方 pinned_at）
            $this->unarchiveBothMembers($membership->member->conversation_id);

            $this->realtime->dispatch(ChatRealtimeService::EVENT_CHAT_SYNC_REQUIRED, $membership->member->conversation_id);

            if ($member->source_type !== Conversation::SOURCE_FLASH_MATCH) {
                DB::afterCommit(static fn () => Event::emit('chat.message_created', [
                    'kind' => 'chat', 'id' => $message->id,
                ]));
            }

            return [$message, true];
        });

        // POST 只回原消息与序号；对端视图 / 本人水位 / 分页位置由 GET（对端设备补拉）承担
        return ['view' => MessagePresenter::renderMany([$message], $userId)[0], 'created' => $created];
    }

    /**
     * 消息增量拉取：默认最近一页升序；after_seq / before_seq 互斥（增量与向前翻页）。
     * 响应除消息页外提供客户端补拉识别即时身份变化所需的全部上下文：当前对端白名单视图、
     * 本人当前身份与已读水位、会话 last_seq，以及继续分别朝 after / before 分页所需的
     * 页首 / 页尾位置（不跨过未返回的消息）。
     * 读序错位防护：成员快照在定位阶段读取，分页完成后用一条有界查询重读双方可变成员字段
     * （联查合并会话 last_seq），peer / me 以最新成员数据渲染——并发亮相提交落在消息页之后
     * 时，同一响应内的 SYSTEM_REVEAL 与 peer.mode 必须一致。只读路径，无锁、无写事务，
     * 游标契约不变。
     *
     * @return array{items: list<array>, has_more: bool, peer: array, me: array, last_seq: string, page: array{first_seq: ?string, last_seq: ?string}}
     * @throws BusinessException 非成员 / 已拉黑 / 不存在 404
     */
    public function listMessages(
        string $userId,
        string $conversationId,
        int $limit = 20,
        ?int $afterSeq = null,
        ?int $beforeSeq = null,
    ): array {
        $userId = strtolower($userId);
        $membership = $this->conversations->locateMembership($userId, $conversationId);
        if ($this->safety->isMutuallyBlocked($userId, $membership->peer->user_id)) {
            throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '会话不存在', 404);
        }
        $limit = min(max($limit, 1), 50);

        $query = Message::query()->scopes(['inConversation' => [$membership->member->conversation_id]]);
        if ($afterSeq !== null) {
            // seq 在会话内唯一，单列升序即全序；取 limit+1 判断后续是否还有
            $rows = $query->scopes(['afterSeq' => [$afterSeq]])->orderBy('seq')->limit($limit + 1)->get();
            $hasMore = $rows->count() > $limit;
            $page = $rows->take($limit);
        } else {
            // 默认与 before_seq 同向取最新 / 更早一页，统一升序返回
            $rows = $query
                ->when($beforeSeq !== null, static fn ($q) => $q->scopes(['beforeSeq' => [$beforeSeq]]))
                ->orderByDesc('seq')
                ->limit($limit + 1)
                ->get();
            $hasMore = $rows->count() > $limit;
            $page = $rows->take($limit)->reverse()->values();
        }

        // 分页完成后重读双方可变成员字段（联查合并会话 last_seq，两条模型查询合为一条有界查询），
        // peer / me 以最新数据渲染，避免定位时的旧快照与消息页错位。
        // 对端按已确认的 user_id 精确取行（鉴权目标与渲染目标同一人）；Eloquent except()
        // 按模型主键重建字典（本模型 primaryKey 为 null），不可用于区分双方
        /** @var Collection<string, ConversationMember> $members */
        $members = ConversationMember::query()
            ->scopes(['ofConversation' => [$membership->member->conversation_id]])
            ->join('conversations', 'conversations.id', '=', 'conversation_members.conversation_id')
            ->addSelect('conversation_members.*', 'conversations.last_seq', 'conversations.closed_at', 'conversations.close_version', 'conversations.reopen_requested_by')
            ->get()
            ->keyBy('user_id');
        $mine = $members->get($userId)
            ?? throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '会话不存在', 404);
        $peer = $members->get($membership->peer->user_id)
            ?? throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '会话不存在', 404);
        $peerView = $this->identity->renderConversationPeersBatch([[
            'revealed' => $peer->identity_revealed,
            'user_id' => $peer->user_id,
            'persona_id' => $peer->persona_id,
        ]])[0];
        $pageSeqs = $page->pluck('seq');

        return [
            'items' => MessagePresenter::renderMany($page, $userId),
            'has_more' => $hasMore,
            'peer' => $peerView,
            'closed' => $mine->closed_at !== null,
            'close_version' => $mine->close_version,
            'reopen_requested' => $mine->reopen_requested_by === $userId,
            'peer_requested' => $mine->reopen_requested_by !== null && $mine->reopen_requested_by !== $userId,
            'me' => [
                'mode' => $mine->initial_mode,
                'persona_id' => $mine->persona_id,
                'revealed' => $mine->identity_revealed,
                'last_read_seq' => (string) $mine->last_read_seq,
            ],
            'last_seq' => (string) $mine->last_seq,
            // 页首 / 页尾：朝 before（页首）/ after（页尾）继续分页的位置；空页为 null
            'page' => [
                'first_seq' => $pageSeqs->isEmpty() ? null : (string) $pageSeqs->first(),
                'last_seq' => $pageSeqs->isEmpty() ? null : (string) $pageSeqs->last(),
            ],
        ];
    }

    /**
     * 上报已读水位：单调更新（不前进零写入），未来水位 400。
     * 只需用户对锁保护关系；last_seq 轻量读裁决未来水位，条件更新原子推进单行。
     * 水位实际推进后，经自端同步任务仅通知本人其他设备刷新（绝不通知对端泄露已读行为）。
     *
     * @return array{last_read_seq: string} 实际生效的本人已读水位
     * @throws BusinessException 非成员 / 已拉黑 / 不存在 404 / 水位超前 400
     * @noinspection PhpDocMissingThrowsInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。
     */
    public function markRead(string $userId, string $conversationId, int $lastReadSeq): array
    {
        $userId = strtolower($userId);
        $membership = $this->conversations->locateMembership($userId, $conversationId);
        $peerId = $membership->peer->user_id;

        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        DB::transaction(function () use ($userId, $membership, $peerId, $lastReadSeq): void {
            $this->safety->lockUserPair($userId, $peerId);
            if ($this->safety->isMutuallyBlocked($userId, $peerId)) {
                throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '会话不存在', 404);
            }
            // 轻量读 last_seq（seq 分配全部经会话行提交）裁决未来水位；不锁会话行
            $lastSeq = (int) Conversation::query()->whereKey($membership->member->conversation_id)->value('last_seq');
            if ($lastReadSeq > $lastSeq) {
                throw new BusinessException(ErrorCode::INVALID_PARAM, '已读水位不能超过最新消息序号', 400);
            }

            // 单调由条件更新原子保证：水位不前进时零写入、不提醒
            $advanced = ConversationMember::query()
                ->scopes([
                    'ofConversation' => [$membership->member->conversation_id],
                    'ofUser' => [$userId],
                ])
                ->where('last_read_seq', '<', $lastReadSeq)
                ->update(['last_read_seq' => $lastReadSeq]) > 0;
            if ($advanced) {
                // 已读行为只属于本人：自端同步任务仅推本人其他设备
                $this->realtime->dispatch(
                    ChatRealtimeService::EVENT_SELF_SYNC_REQUIRED,
                    $membership->member->conversation_id,
                    targetUserId: $userId,
                );
            }
        });

        // 返回实际状态：回退请求与并发推进后的真实水位
        $actual = (int) ConversationMember::query()
            ->scopes([
                'ofConversation' => [$membership->member->conversation_id],
                'ofUser' => [$userId],
            ])
            ->value('last_read_seq');

        return ['last_read_seq' => (string) $actual];
    }

    /**
     * 单向亮出真身：本人不可逆亮相。用户对锁已串行同一对的亮相，锁内成员状态即当前真相：
     * 先按锁内状态裁决重复（已亮相零写入直接返回），再按模块锁序锁本人用户行校验资格
     * （禁言不能产生亮相系统消息），最后同一事务内写会话行锁下的 SYSTEM_REVEAL 与成员亮相状态。
     *
     * @return array{revealed: bool, revealed_at: ?string} 实际状态
     * @throws BusinessException 非成员 / 已拉黑 / 对端不活跃 404 / 发言资格 403
     * @throws Throwable 事务回滚后向全局异常处理器传播底层异常
     */
    public function reveal(string $userId, string $conversationId): array
    {
        $userId = strtolower($userId);
        $membership = $this->conversations->locateMembership($userId, $conversationId);
        $peerId = $membership->peer->user_id;

        DB::transaction(function () use ($userId, $membership, $peerId): void {
            $this->safety->lockUserPair($userId, $peerId);
            if ($this->safety->isMutuallyBlocked($userId, $peerId)
                || !$this->identity->isUserActive($peerId)) {
                throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '会话不存在', 404);
            }

            // 锁内成员状态裁决重复（成员行联查一并取会话 last_seq）：已亮相 200 不再写
            $member = $this->memberWithLastSeq($membership->member->conversation_id, $userId);
            if ($member->closed_at !== null) {
                throw new BusinessException(ErrorCode::CONVERSATION_CLOSED, '会话已关闭', 409);
            }
            if ($member->identity_revealed) {
                return;
            }

            // 亮相产生系统消息：先锁本人用户行校验发言资格（锁序 users → conversations → members）
            $this->identity->assertAuthorAllowedForWrite($userId, ConversationMember::MODE_REAL, null);
            $this->appendMessage(
                (int) $member->last_seq,
                $membership->member->conversation_id,
                $userId,
                Message::TYPE_SYSTEM_REVEAL,
                new stdClass(),
                null,
                self::REVEAL_PREVIEW,
            );
            ConversationMember::query()
                ->scopes([
                    'ofConversation' => [$membership->member->conversation_id],
                    'ofUser' => [$userId],
                ])
                ->update(['identity_revealed' => true, 'revealed_at' => CarbonImmutable::now()]);
            // 首次亮真身是有效活动：解除双方归档（重复亮相零写入不经过此处）
            $this->unarchiveBothMembers($membership->member->conversation_id);

            // 首次亮相对端收 PEER_REVEALED，本人收 SELF_SYNC_REQUIRED（亮相状态与双方归档
            // 解除都属本人可见状态，本人其他设备需刷新）；提交后投递，重复亮相零写入无任何事件
            $this->realtime->dispatch(ChatRealtimeService::EVENT_PEER_REVEALED, $membership->member->conversation_id, $userId);
            $this->realtime->dispatch(
                ChatRealtimeService::EVENT_SELF_SYNC_REQUIRED,
                $membership->member->conversation_id,
                targetUserId: $userId,
            );
        });

        // 返回实际状态（重复亮相也返回当前亮相状态与时间）
        $member = ConversationMember::query()
            ->scopes([
                'ofConversation' => [$membership->member->conversation_id],
                'ofUser' => [$userId],
            ])
            ->first()
            ?? throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '会话不存在', 404);

        return [
            'revealed' => $member->identity_revealed,
            'revealed_at' => $member->revealed_at?->utc()->toIso8601String(),
        ];
    }

    /**
     * 撤回本人发送的图文消息（TEXT / IMAGE）：服务端创建时间起 recall_window_seconds 窗口内，
     * 已读不影响撤回。首次撤回经 appendMessage 唯一写入口分配控制 seq 写 SYSTEM_RECALL，
     * 同事务标记原行（recalled_at / recall_seq 成对，body 清空为 {}——撤回原文不在任何接口
     * 泄露，独立留证表待人工审核后台里程碑评估）、推进预览「撤回了一条消息」并使会话上浮
     * （不清空双方归档）；提交后投递 CHAT_SYNC_REQUIRED 通知双方。
     * 幂等：本人已撤回的可撤回消息原样返回同一 {target_seq, recall_seq}，不推进 seq 不再提醒。
     * 他人消息与 SYSTEM_* 控制消息 409 不可撤回；窗口外 409 已过期；已读不拦截。
     * 撤回写开关（chat.recall_enabled，上线前默认 false）：成员资格与拉黑复核照常，
     * 新撤回一律 409 MESSAGE_RECALL_DISABLED；历史占位与控制消息读端、本人已成功撤回的
     * 重试幂等均不受开关影响（回退先关新写入，保留能解析控制消息的读端）。
     *
     * @return array{target_seq: string, recall_seq: string}
     * @throws BusinessException 非成员 / 已拉黑 / 不存在 404 / 消息不存在 404 /
     *                          不可撤回 409 MESSAGE_RECALL_NOT_ALLOWED / 超窗 409 MESSAGE_RECALL_EXPIRED /
     *                          开关关闭 409 MESSAGE_RECALL_DISABLED
     * @noinspection PhpDocMissingThrowsInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。
     */
    public function recall(string $userId, string $conversationId, int $seq): array
    {
        $userId = strtolower($userId);
        $membership = $this->conversations->locateMembership($userId, $conversationId);
        $peerId = $membership->peer->user_id;

        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        [$targetSeq, $recallSeq] = DB::transaction(function () use ($userId, $membership, $peerId, $seq): array {
            $this->safety->lockUserPair($userId, $peerId);
            if ($this->safety->isMutuallyBlocked($userId, $peerId)) {
                throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '会话不存在', 404);
            }
            $conversationId = $membership->member->conversation_id;

            // 会话内 seq 唯一：目标不存在统一 404 NOT_FOUND（成员资格已先行裁决）
            $target = Message::query()
                ->scopes(['inConversation' => [$conversationId]])
                ->where('seq', $seq)
                ->first()
                ?? throw new BusinessException(ErrorCode::NOT_FOUND, '消息不存在', 404);

            if ($target->recalled_at !== null) {
                // 幂等重放：本人已撤回的可撤回消息原样返回（约束保证可撤回类型才可能有 recalled_at）
                if ($target->sender_user_id === $userId) {
                    return [$target->seq, $target->recall_seq];
                }
                throw new BusinessException(ErrorCode::MESSAGE_RECALL_NOT_ALLOWED, '仅能撤回本人发送的文字、图片或语音消息', 409);
            }
            $member = $this->memberWithLastSeq($conversationId, $userId);
            if ($member->source_type === Conversation::SOURCE_FLASH_MATCH) {
                throw new BusinessException(ErrorCode::MESSAGE_RECALL_NOT_ALLOWED, '闪聊不支持撤回', 409);
            }
            // 亮真身 / 撤回控制消息与他人的消息一律不可撤回（已读状态不影响）
            if ($target->sender_user_id !== $userId
                || !in_array($target->msg_type, [Message::TYPE_TEXT, Message::TYPE_IMAGE, Message::TYPE_VOICE], true)) {
                throw new BusinessException(ErrorCode::MESSAGE_RECALL_NOT_ALLOWED, '仅能撤回本人发送的文字、图片或语音消息', 409);
            }
            // 新撤回写开关门禁：在成员与拉黑复核、目标与类型裁决之后——身份 / 关系 / 目标错误
            // 契约（404 / 409 NOT_ALLOWED）保持不变，仅真实的新撤回写路径被开关拦下
            if (!$this->recallEnabled) {
                throw new BusinessException(ErrorCode::MESSAGE_RECALL_DISABLED, '消息撤回暂未开放', 409);
            }
            // 服务端创建时间起窗口裁决（可控时钟注入测试；完整微秒精确比较，不做整秒截断）：
            // 恰好 120 秒边界仍可撤回，超过任意微秒即 409；已读不影响撤回
            if (CarbonImmutable::now()->greaterThan($target->created_at->addSeconds($this->recallWindowSeconds))) {
                throw new BusinessException(ErrorCode::MESSAGE_RECALL_EXPIRED, '已超过可撤回时间窗口', 409);
            }

            // 首次撤回：appendMessage 分配控制 seq 并推进预览（撤回不清空双方归档）；
            if ($target->msg_type !== Message::TYPE_TEXT && isset($target->body['media_id'])) {
                MediaFacade::release('CHAT_' . $target->msg_type, $membership->member->conversation_id, $target->body['media_id']);
            }
            // recalled_at 与控制消息同刻，成对标记原行并把原文清空为 {}
            $control = $this->appendMessage(
                (int) $member->last_seq,
                $conversationId,
                $userId,
                Message::TYPE_SYSTEM_RECALL,
                ['target_seq' => (string) $target->seq],
                null,
                self::RECALL_PREVIEW,
            );
            Message::query()
                ->scopes(['inConversation' => [$conversationId]])
                ->where('seq', $target->seq)
                ->update([
                    'recalled_at' => $control->created_at->format('Y-m-d\TH:i:s.uP'),
                    'recall_seq' => $control->seq,
                    'body' => '{}',
                ]);

            $this->realtime->dispatch(ChatRealtimeService::EVENT_CHAT_SYNC_REQUIRED, $conversationId);

            return [$target->seq, $control->seq];
        });

        return ['target_seq' => (string) $targetSeq, 'recall_seq' => (string) $recallSeq];
    }

    /** 本人成员行联查会话 last_seq：锁内的成员状态读取一次带回 seq 分配所需的水位 */
    private function memberWithLastSeq(string $conversationId, string $userId): ConversationMember
    {
        return ConversationMember::query()
            ->scopes([
                'ofConversation' => [$conversationId],
                'ofUser' => [$userId],
            ])
            ->join('conversations', 'conversations.id', '=', 'conversation_members.conversation_id')
            ->addSelect('conversation_members.*', 'conversations.last_seq', 'conversations.closed_at', 'conversations.source_type')
            ->first()
            ?? throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '会话不存在', 404);
    }

    /**
     * seq 分配与消息写入的唯一实现（每会话唯一写入口，调用方已持用户对锁并完成资格与关系复核）：
     * next seq 来自锁内成员行联查读到的会话当前水位；先以单条 Eloquent UPDATE 推进
     * last_seq / 末条预览与时间（UPDATE 自身持有会话行锁，位于用户对锁之后），再插入消息——
     * 同一事务内任一步失败整体回滚，seq 分配不残留半途结果。发送与亮相共用，避免双份事务逻辑。
     * last_msg_at 必须按 Conversation 模型的日期格式显式序列化（fromDateTime）：查询构造器
     * update 的绑定经 SQL Grammar 只保留秒级精度，而模型 save 路径为 Y-m-d H:i:s.uP——
     * 游标 keyset 与同秒内最近活动排序依赖微秒与时区精度；Message 的 created_at 走模型
     * create，两者使用同一冻结时刻序列化。
     */
    private function appendMessage(
        int $lastSeq,
        string $conversationId,
        string $senderUserId,
        string $msgType,
        stdClass|array $body,
        ?string $clientMsgId,
        string $preview,
        bool $flash = false,
    ): Message {
        $seq = $lastSeq + 1;
        $now = CarbonImmutable::now();
        $updated = Conversation::query()->whereKey($conversationId)
            ->when($flash, static fn ($query) => $query->scopes(['liveFlash' => [$conversationId]]))
            ->update([
                'last_seq' => $seq,
                'last_msg_preview' => $preview,
                'last_msg_at' => $flash ? new \Illuminate\Database\Query\Expression('clock_timestamp()') : (new Conversation)->fromDateTime($now),
            ]);

        if (!$updated) {
            throw new BusinessException(ErrorCode::CONVERSATION_CLOSED, '会话已结束', 409);
        }

        return Message::query()->create([
            'id' => UuidV7::generate(),
            'conversation_id' => $conversationId,
            'seq' => $seq,
            'sender_user_id' => $senderUserId,
            'msg_type' => $msgType,
            'body' => $body,
            'client_msg_id' => $clientMsgId,
            'created_at' => $now,
        ]);
    }

    /**
     * 新发有效消息 / 首次亮真身解除双方归档（调用方已持用户对锁、处于原写事务内）：
     * 只清 archived_at，不影响未归档方的 pinned_at；幂等重放、重复亮相、已读、撤回
     * 均不经过此路径。条件更新以受影响行数保证仅在确有归档行时写入。
     */
    private function unarchiveBothMembers(string $conversationId): void
    {
        ConversationMember::query()
            ->scopes(['ofConversation' => [$conversationId]])
            ->whereNotNull('archived_at')
            ->update(['archived_at' => null]);
    }
}
