<?php

namespace app\queue\redis\fast;

use app\Modules\Notification\Service\NotificationRealtimeService;
use support\Container;
use Webman\RedisQueue\Consumer;

/**
 * 站内通知实时刷新消费者（consumer_fast 独立进程池，Event 驱动）。
 *
 * 队列 `notification-realtime` 承载通知新增与已读状态变更后的 WS 刷新信号，
 * 消费者仅做反序列化与委托，现场经容器解析无状态单例 NotificationRealtimeService。
 */
class NotificationRealtimeConsumer implements Consumer
{
    /** @var string 队列名，与投递端 Redis::send(NotificationRealtimeService::QUEUE, ...) 保持一致 */
    public string $queue = NotificationRealtimeService::QUEUE;

    /** @var string 使用 redis-queue 插件自身连接，避免与业务 Redis 连接混用 */
    public string $connection = 'default';

    public function consume($data): void
    {
        Container::get(NotificationRealtimeService::class)->consume((array) $data);
    }
}
