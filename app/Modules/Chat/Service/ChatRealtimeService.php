<?php

declare(strict_types=1);

namespace app\Modules\Chat\Service;

use app\Modules\Chat\Model\ConversationMember;
use app\Modules\Chat\Model\FlashRequest;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use app\support\Realtime\RealtimePusher;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use support\Log;
use Throwable;
use Webman\RedisQueue\Redis;

/**
 * 实时提醒消费与投递（chat-realtime 队列）：把按目标循环的事件发布同步回环 HTTP 隔离出业务 Worker（不做发送前频道查询）。
 *
 * 帧合约：payload data={}，禁止会话 ID、序号、正文与任何身份进入实时帧；
 * 客户端收到后统一走 HTTP after_seq / 会话接口补齐（既有失效订阅存在残余提示窗口，
 * 实时事件为尽力投递）。任务只携带内部标识（事件、会话、亮相者 / 自端目标），推送目标
 * 一律按会话的两个成员行现场裁决，绝不使用任务自带的目标列表；自端事件（SELF_SYNC_REQUIRED，
 * 已读水位实际推进与本人偏好实际变化时投递）只推任务指定的目标本人，且消费时复核其成员
 * 资格——绝不向对端泄露已读行为或个人设置。授权以现行 PG Safety 关系为真值
 * （isMutuallyBlocked），无本地派生状态；亮相事件必须携带成员身份的亮相者，否则任务无效。
 * 回环调用前逐个复核账号资格（注销 / 封禁目标停止提醒）；单个目标推送失败只记 warning
 * （不影响队列确认）。本服务无状态（不持连接），容器装配 singleton。
 */
final readonly class ChatRealtimeService
{
    public const string QUEUE = 'chat-realtime';

    public const string EVENT_CHAT_SYNC_REQUIRED = 'CHAT_SYNC_REQUIRED';

    public const string EVENT_PEER_REVEALED = 'PEER_REVEALED';

    /** 自端同步：已读水位实际推进 / 本人会话偏好实际变化，仅推本人其他设备刷新 */
    public const string EVENT_SELF_SYNC_REQUIRED = 'SELF_SYNC_REQUIRED';

    public function __construct(
        private RealtimePusher $pusher,
        private SafetyFacadeInterface $safety,
        private IdentityFacadeInterface $identity,
    ) {
    }

    /**
     * 提交后投递实时提醒任务（DB::afterCommit 注册，最外层事务提交后才执行，回滚不投递）：
     * 把回环事件发布 HTTP 隔离到 chat-realtime 消费进程（不做发送前频道查询）。
     * 任务只携带内部定位标识（事件、会话、亮相者 / 自端目标），推送目标由消费者按会话成员行
     * 现场裁决；WS 关闭、consumer_fast 关闭或推送凭据缺失时不投递避免积压；
     * 客户端拒绝（send 返回 false）与投递异常都只按失败告警，不影响已提交的 HTTP 结果，
     * HTTP after_seq 仍可补齐。
     */
    public function dispatch(string $event, string $conversationId, ?string $actorUserId = null, ?string $targetUserId = null): void
    {
        DB::afterCommit(static function () use ($event, $conversationId, $actorUserId, $targetUserId): void {
            try {
                $push = config('plugin.webman.push.app');
                if (!$push || !$push['enable'] || $push['app_key'] === '' || $push['app_secret'] === '') {
                    return;
                }
                // consumer_fast 进程池关闭时不投递：无人消费的队列只会积压（与 config/process.php 同一开关）
                if (!config('process.consumer_fast.enable')) {
                    return;
                }
                $job = $event === 'FLASH_SYNC_REQUIRED'
                    ? ['event' => $event, 'request_id' => $conversationId]
                    : ['event' => $event, 'conversation_id' => $conversationId];
                if ($actorUserId !== null) {
                    $job['actor_user_id'] = $actorUserId;
                }
                if ($targetUserId !== null) {
                    $job['target_user_id'] = $targetUserId;
                }
                // 队列客户端返回 false 表示未入队：按失败告警，不影响已提交的业务结果
                if (Redis::send(self::QUEUE, $job) === false) {
                    Log::warning('chat-realtime 投递失败', ['reason' => 'client_rejected']);
                }
            } catch (Throwable $e) {
                Log::warning('chat-realtime 投递失败', ['exception' => $e::class]);
            }
        });
    }

    public function consume(array $data): void
    {
        // 形状守卫先于归一化：conversation_id / actor / target 必须是字符串（数组等非法类型静默丢弃，
        // 绝不触发 (string) array 的 warning）
        $rawConversationId = $data['conversation_id'] ?? null;
        $conversationId = is_string($rawConversationId) ? strtolower($rawConversationId) : '';
        $event = $data['event'] ?? null;
        $requestId = $data['request_id'] ?? null;
        if ($event === 'FLASH_SYNC_REQUIRED' && is_string($requestId) && strlen($requestId) === 36 && Uuid::isValid($requestId)) {
            $user = FlashRequest::query()->whereKey($requestId)->whereIn('state', ['MATCHED', 'ENDED'])->value('user_id');
            if ($user && $this->identity->isUserActive($user)) {
                $this->pusher->pushToUser($user, $event, []);
            }

            return;
        }
        $actorUserId = isset($data['actor_user_id']) && is_string($data['actor_user_id'])
            ? strtolower($data['actor_user_id'])
            : null;
        $targetUserId = isset($data['target_user_id']) && is_string($data['target_user_id'])
            ? strtolower($data['target_user_id'])
            : null;
        $isEvent = static fn (string $candidate): bool => is_string($event) && $event === $candidate;
        if (strlen($conversationId) !== 36 || !Uuid::isValid($conversationId)
            || (!$isEvent(self::EVENT_CHAT_SYNC_REQUIRED)
                && !$isEvent(self::EVENT_PEER_REVEALED)
                && !$isEvent(self::EVENT_SELF_SYNC_REQUIRED))) {
            return;
        }
        // 事件专属定位标识形状守卫：亮相任务必须携带成员亮相者，自端任务必须携带目标本人
        if ($isEvent(self::EVENT_PEER_REVEALED)
            && ($actorUserId === null || strlen($actorUserId) !== 36 || !Uuid::isValid($actorUserId))) {
            return;
        }
        if ($isEvent(self::EVENT_SELF_SYNC_REQUIRED)
            && ($targetUserId === null || strlen($targetUserId) !== 36 || !Uuid::isValid($targetUserId))) {
            return;
        }

        // 目标按两个成员行现场裁决（不接受任务自带目标）；授权查 PG 真值，无本地派生状态
        $members = ConversationMember::query()->scopes(['ofConversation' => [$conversationId]])
            ->join('conversations', 'conversations.id', '=', 'conversation_members.conversation_id')
            ->orderBy('user_id')->get(['user_id', 'source_type']);
        if ($members->count() !== 2 || ($members[0]->source_type === 'FLASH_MATCH' && !FlashService::alive($conversationId))
            || $this->safety->isMutuallyBlocked($members[0]->user_id, $members[1]->user_id)) {
            return;
        }
        $memberIds = [$members[0]->user_id, $members[1]->user_id];
        $targets = match ((string) $event) {
            self::EVENT_CHAT_SYNC_REQUIRED => $memberIds,
            self::EVENT_PEER_REVEALED => in_array($actorUserId, $memberIds, true)
                ? array_values(array_diff($memberIds, [$actorUserId]))
                : null, // 亮相者不是会话成员：任务无效
            // 自端同步只推目标本人；目标不是会话成员（含伪造对端定位之外的任意 ID）任务无效
            self::EVENT_SELF_SYNC_REQUIRED => in_array($targetUserId, $memberIds, true) ? [$targetUserId] : null,
        };
        if ($targets === null) {
            return;
        }

        foreach ($targets as $target) {
            // 回环调用前复核账号资格：注销 / 封禁目标停止提醒
            if (!$this->identity->isUserActive($target)) {
                continue;
            }
            try {
                $this->pusher->pushToUser($target, (string) $event, []);
            } catch (Throwable $e) {
                Log::warning('chat-realtime 推送失败', ['exception' => $e::class]);
            }
        }
    }
}
