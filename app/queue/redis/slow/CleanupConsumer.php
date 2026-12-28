<?php

namespace app\queue\redis\slow;

use app\Modules\Media\Service\MediaService;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use support\Container;
use Webman\RedisQueue\Consumer;

/**
 * 低优先级清理消费者（独立进程池，Event 驱动）。
 *
 * 队列 `cleanup-low` 承载 RustFS 废弃媒体删除、异步统计归档等。
 * 允许延迟，但同样涉及外部慢 I/O（对象存储接口），故放在慢队列进程池。
 */
class CleanupConsumer implements Consumer
{
    /** @var string 队列名，与投递端 Client::send('cleanup-low', ...) 保持一致 */
    public string $queue = 'cleanup-low';

    public string $connection = 'default';

    public function consume($data): void
    {
        if (is_string($data['cleanup_key'] ?? null)) {
            Container::get(MediaService::class)->cleanup($data['cleanup_key']);

            return;
        }
        if (!is_string($data['id'] ?? null) || !Uuid::isValid($data['id'])) {
            throw new InvalidArgumentException('媒体任务 ID 无效');
        }
        Container::get(MediaService::class)->process($data['id']);
    }
}
