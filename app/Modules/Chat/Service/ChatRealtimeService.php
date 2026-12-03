<?php

declare(strict_types=1);

namespace app\Modules\Chat\Service;

use app\Modules\Chat\Model\ConversationMember;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use app\support\Realtime\RealtimePusher;
use Ramsey\Uuid\Uuid;
use support\Log;
use Throwable;

/**
 * 实时提醒消费（chat-realtime 队列）：把频道查询与事件发布两次同步 HTTP 隔离出业务 Worker。
 *
 * 帧合约：payload data={}，禁止会话 ID、序号、正文与任何身份进入实时帧；
 * 客户端收到后统一走 HTTP after_seq / 会话接口补齐（既有失效订阅存在残余提示窗口，
 * 实时事件为尽力投递）。任务只携带内部标识（事件、会话、亮相者），推送目标一律按
 * 会话的两个成员行现场裁决，绝不使用任务自带的目标列表；
 * 授权以现行 PG Safety 关系为真值（isMutuallyBlocked），不依赖可能滞后的会话 status；
 * 亮相事件必须携带成员身份的亮相者，否则任务无效。回环调用前逐个复核账号资格
 * （注销 / 封禁目标停止提醒）；单个目标推送失败只记 warning（不影响队列确认）。
 * 本服务无状态（不持连接），容器装配 singleton。
 */
final readonly class ChatRealtimeService
{
    public const string QUEUE = 'chat-realtime';

    public const string EVENT_CHAT_SYNC_REQUIRED = 'CHAT_SYNC_REQUIRED';

    public const string EVENT_PEER_REVEALED = 'PEER_REVEALED';

    public function __construct(
        private RealtimePusher $pusher,
        private SafetyFacadeInterface $safety,
        private IdentityFacadeInterface $identity,
    ) {
    }

    public function consume(array $data): void
    {
        // 形状守卫先于归一化：conversation_id / actor 必须是字符串（数组等非法类型静默丢弃，
        // 绝不触发 (string) array 的 warning）
        $rawConversationId = $data['conversation_id'] ?? null;
        $conversationId = is_string($rawConversationId) ? strtolower($rawConversationId) : '';
        $event = $data['event'] ?? null;
        $actorUserId = isset($data['actor_user_id']) && is_string($data['actor_user_id'])
            ? strtolower($data['actor_user_id'])
            : null;
        $isEvent = static fn (string $candidate): bool => is_string($event) && $event === $candidate;
        if (strlen($conversationId) !== 36 || !Uuid::isValid($conversationId)
            || (!$isEvent(self::EVENT_CHAT_SYNC_REQUIRED) && !$isEvent(self::EVENT_PEER_REVEALED))) {
            return;
        }
        if ($isEvent(self::EVENT_PEER_REVEALED)
            && ($actorUserId === null || strlen($actorUserId) !== 36 || !Uuid::isValid($actorUserId))) {
            return;
        }

        // 目标按两个成员行现场裁决（不接受任务自带目标）；授权查 PG 真值，不用可能滞后的 status
        $members = ConversationMember::query()->scopes(['ofConversation' => [$conversationId]])->orderBy('user_id')->get(['user_id']);
        if ($members->count() !== 2
            || $this->safety->isMutuallyBlocked($members[0]->user_id, $members[1]->user_id)) {
            return;
        }
        $memberIds = [$members[0]->user_id, $members[1]->user_id];
        $targets = match (true) {
            $isEvent(self::EVENT_CHAT_SYNC_REQUIRED) => $memberIds,
            in_array($actorUserId, $memberIds, true) => array_values(array_diff($memberIds, [$actorUserId])),
            default => null, // 亮相者不是会话成员：任务无效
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
