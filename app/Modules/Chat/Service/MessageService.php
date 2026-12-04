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
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;
use support\Log;
use Throwable;
use Webman\RedisQueue\Redis;

/**
 * 消息：seq 可靠同步（幂等发送 / 增量拉取 / 已读水位）与单向亮真身。
 *
 * 并发约定（锁协议：用户对咨询锁 → users/personas 行锁 → conversations 行 UPDATE → messages）：
 * - 写路径（发送 / 亮相）在单个 PG 事务内先取 Safety 用户对咨询锁（与拉黑协议共用），
 *   复核拉黑与对端资格（PG 真值）；本人成员行联查会话 last_seq 一次读出，之后经
 *   appendMessage 以 Eloquent UPDATE 推进水位（UPDATE 自身持会话行锁）并插入消息——
 *   每会话唯一 seq 写入口在用户对锁内串行；消息、成员状态、预览与 seq 同事务写入，
 *   任一失败整体回滚；
 * - 亮相以条件 UPDATE 的受影响行数作为唯一成功门（锁内状态裁决，重复亮相零写入），
 *   只在成功推进一行后才分配 seq 与插入 SYSTEM_REVEAL，全部同一事务；
 * - 发送按锁内当前亮相状态裁决发言模式：已亮相（含 REAL 成员）以真身发言，
 *   未亮相以初始分身发言（软删分身经资格校验拒绝）；
 * - 幂等先查再分配 seq：用户对锁内串行，同一 client_msg_id 同正文 200 原序号、
 *   不同正文 409，唯一约束只作不变式兜底；
 * - 已读只需用户对锁保护关系，轻量读 last_seq 做未来水位裁决，条件更新推进单行水位；
 * - 读路径无锁：拉黑判定查 PG 真值，已拉黑会话对双方隐藏（统一 404）；
 * - 敏感词初筛（纯 CPU DFA）与请求解析在事务前；渲染、Redis 投递、实时 HTTP 全部在事务后；
 * - 实时提醒经 DB::afterCommit 投递 chat-realtime 队列（同步回环推送 HTTP 隔离出业务 Worker，不做发送前频道查询），
 *   WS 或 consumer_fast 关闭时不投递避免积压；投递失败只影响提醒，HTTP after_seq 仍可补齐。
 * 本服务无状态（不持连接），容器装配 singleton。
 */
final readonly class MessageService
{
    /** 列表预览的必要截断：最长保留 120 个字符，避免把整条正文塞进会话列表 */
    private const int PREVIEW_MAX_CHARS = 120;

    /** SYSTEM_REVEAL 的固定预览文案（对双方一致，不区分视角） */
    private const string REVEAL_PREVIEW = '亮出了真身';

    public function __construct(
        private IdentityFacadeInterface $identity,
        private SafetyFacadeInterface $safety,
        private ConversationService $conversations,
    ) {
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
        // 敏感词初筛与预览截断：纯内存操作，事务前执行
        $this->safety->assertTextSafe($text);
        $userId = strtolower($userId);
        $membership = $this->conversations->locateMembership($userId, $conversationId);
        $peerId = $membership->peer->user_id;
        $preview = mb_substr($text, 0, self::PREVIEW_MAX_CHARS);

        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        [$message, $created] = DB::transaction(function () use ($userId, $membership, $peerId, $clientMsgId, $text, $preview): array {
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
                if (($replayed->body['text'] ?? null) === $text) {
                    return [$replayed, false];
                }
                throw new BusinessException(ErrorCode::SEQ_CONFLICT, 'client_msg_id 已被不同内容占用', 409);
            }

            // 本人成员当前状态与会话 last_seq 一并读出（成员行联查，替代独立的会话 SELECT FOR UPDATE）
            $member = $this->memberWithLastSeq($membership->member->conversation_id, $userId);
            // 发言资格按锁内当前亮相状态裁决：已亮相（含 REAL 成员）以真身发言；
            // 未亮相以初始分身发言（软删分身被资格校验拒绝，历史保留）
            [$mode, $personaId] = $member->identity_revealed
                ? [ConversationMember::MODE_REAL, null]
                : [$member->initial_mode, $member->persona_id];
            $this->identity->assertAuthorAllowedForWrite($userId, $mode, $personaId);

            $message = $this->appendMessage(
                (int) $member->last_seq,
                $membership->member->conversation_id,
                $userId,
                Message::TYPE_TEXT,
                ['text' => $text],
                $clientMsgId,
                $preview,
            );

            $this->dispatchRealtime(ChatRealtimeService::EVENT_CHAT_SYNC_REQUIRED, $membership->member->conversation_id);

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
            ->addSelect('conversation_members.*', 'conversations.last_seq')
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

            // 单调由条件更新原子保证：水位不前进时零写入
            ConversationMember::query()
                ->scopes([
                    'ofConversation' => [$membership->member->conversation_id],
                    'ofUser' => [$userId],
                ])
                ->where('last_read_seq', '<', $lastReadSeq)
                ->update(['last_read_seq' => $lastReadSeq]);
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

            $this->dispatchRealtime(ChatRealtimeService::EVENT_PEER_REVEALED, $membership->member->conversation_id, $userId);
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

    /** 本人成员行联查会话 last_seq：锁内的成员状态读取一次带回 seq 分配所需的水位 */
    private function memberWithLastSeq(string $conversationId, string $userId): ConversationMember
    {
        return ConversationMember::query()
            ->scopes([
                'ofConversation' => [$conversationId],
                'ofUser' => [$userId],
            ])
            ->join('conversations', 'conversations.id', '=', 'conversation_members.conversation_id')
            ->addSelect('conversation_members.*', 'conversations.last_seq')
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
    ): Message {
        $seq = $lastSeq + 1;
        $now = CarbonImmutable::now();
        Conversation::query()->whereKey($conversationId)
            ->update([
                'last_seq' => $seq,
                'last_msg_preview' => $preview,
                'last_msg_at' => (new Conversation)->fromDateTime($now),
            ]);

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
     * 提交后投递实时提醒任务：把回环事件发布 HTTP 隔离到 chat-realtime 消费进程（不做发送前频道查询）。
     * 任务只携带内部标识（事件、会话、亮相者），推送目标由消费者按会话成员行现场裁决；
     * WS 关闭、consumer_fast 关闭或推送凭据缺失时不投递避免积压；
     * 客户端拒绝（send 返回 false）与投递异常都只按失败告警，不影响已提交的 HTTP 结果，
     * HTTP after_seq 仍可补齐。
     */
    private function dispatchRealtime(string $event, string $conversationId, ?string $actorUserId = null): void
    {
        DB::afterCommit(static function () use ($event, $conversationId, $actorUserId): void {
            try {
                $push = config('plugin.webman.push.app');
                if (!$push || !$push['enable'] || $push['app_key'] === '' || $push['app_secret'] === '') {
                    return;
                }
                // consumer_fast 进程池关闭时不投递：无人消费的队列只会积压（与 config/process.php 同一开关）
                if (!config('process.consumer_fast.enable')) {
                    return;
                }
                $job = ['event' => $event, 'conversation_id' => $conversationId];
                if ($actorUserId !== null) {
                    $job['actor_user_id'] = $actorUserId;
                }
                // 队列客户端返回 false 表示未入队：按失败告警，不影响已提交的业务结果
                if (Redis::send(ChatRealtimeService::QUEUE, $job) === false) {
                    Log::warning('chat-realtime 投递失败', ['reason' => 'client_rejected']);
                }
            } catch (Throwable $e) {
                Log::warning('chat-realtime 投递失败', ['exception' => $e::class]);
            }
        });
    }
}
