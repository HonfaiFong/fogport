<?php

namespace app\queue\redis\slow;

use app\Modules\Safety\Service\ModerationService;
use support\Container;
use Webman\RedisQueue\Consumer;

/**
 * 内容机审消费者（独立进程池，Event 驱动）。
 *
 * 队列 `moderation-normal` 承载三方文本/图片内容安全审核。
 * 外部审核接口可能耗时数秒甚至超时，因此由独立进程池处理，
 * 使其阻塞不影响推送与常规业务。消费者只做反序列化与委托：
 * 容器现场解析 ModerationService（无状态单例，不持 Redis 连接），不在消费者属性里缓存。
 */
class ModerationConsumer implements Consumer
{
    /** @var string 队列名，与投递端 Client::send('moderation-normal', ...) 保持一致 */
    public string $queue = 'moderation-normal';

    public string $connection = 'default';

    public function consume($data): void
    {
        Container::get(ModerationService::class)->consume((array) $data);
    }
}
