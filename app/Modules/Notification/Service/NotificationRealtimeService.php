<?php

declare(strict_types=1);

namespace app\Modules\Notification\Service;

use app\Modules\Identity\Facade\IdentityFacadeInterface;
use app\Modules\Notification\Model\Notification;
use app\support\Realtime\RealtimePusher;
use Ramsey\Uuid\Uuid;
use support\Log;
use Throwable;

/**
 * 站内通知实时刷新消费（notification-realtime 队列，consumer_fast 进程池）。
 *
 * 任务仅接受 notification_id：校验形状后查询本模块 notifications 表决定收件人频道归属，
 * 绝不信任外部 targets 或 user_id；推送前复核账号活跃状态（封禁 / 注销不推送）；
 * 帧载荷固定 data={}（NOTIFICATION_SYNC_REQUIRED），推送失败只记 warning。
 * 本类无状态，容器装配 singleton。
 */
final readonly class NotificationRealtimeService
{
    public const string QUEUE = 'notification-realtime';

    public const string EVENT_NOTIFICATION_SYNC_REQUIRED = 'NOTIFICATION_SYNC_REQUIRED';

    public function __construct(
        private RealtimePusher $pusher,
        private IdentityFacadeInterface $identity,
    ) {
    }

    public function consume(array $data): void
    {
        // 形状守卫先于归一化：仅接受字符串 UUID notification_id，忽略任何外部 targets 等字段
        $rawId = $data['notification_id'] ?? null;
        if (!is_string($rawId)) {
            return;
        }
        $notificationId = strtolower($rawId);
        if (strlen($notificationId) !== 36 || !Uuid::isValid($notificationId)) {
            return;
        }

        // 从本模块记录决定频道归属；记录不存在静默结束
        $recipientId = Notification::query()->whereKey($notificationId)->value('user_id');
        if (!is_string($recipientId) || $recipientId === '') {
            return;
        }
        $recipientId = strtolower($recipientId);

        // 推送前复核收件人账号资格：注销 / 封禁停止提醒
        if (!$this->identity->isUserActive($recipientId)) {
            return;
        }

        try {
            $this->pusher->pushToUser($recipientId, self::EVENT_NOTIFICATION_SYNC_REQUIRED, []);
        } catch (Throwable $e) {
            try {
                Log::warning('notification-realtime 推送失败', ['exception' => $e::class]);
            } catch (Throwable) {
                error_log('notification-realtime 推送失败');
            }
        }
    }
}
