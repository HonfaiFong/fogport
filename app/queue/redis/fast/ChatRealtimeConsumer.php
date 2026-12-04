<?php

namespace app\queue\redis\fast;

use app\Modules\Chat\Service\ChatRealtimeService;
use support\Container;
use Webman\RedisQueue\Consumer;

/**
 * 实时提醒消费者（独立进程池，Event 驱动）。
 *
 * 队列 `chat-realtime` 承载私聊消息 / 亮相的 WS 提醒任务。按会话成员向私有频道发布
 * 事件的同步回环 HTTP 放这里与业务 Worker 隔离（不做发送前频道查询）；投递失败只影响提醒，客户端经
 * HTTP after_seq 补齐。消费者只做反序列化与委托：
 * 容器现场解析 ChatRealtimeService（无状态单例，不在消费者属性里缓存）。
 */
class ChatRealtimeConsumer implements Consumer
{
    /** @var string 队列名，与投递端 Redis::send(ChatRealtimeService::QUEUE, ...) 保持一致 */
    public string $queue = ChatRealtimeService::QUEUE;

    /** @var string 使用 redis-queue 插件自身连接，避免与业务 Redis 连接混用 */
    public string $connection = 'default';

    public function consume($data): void
    {
        Container::get(ChatRealtimeService::class)->consume((array) $data);
    }
}
