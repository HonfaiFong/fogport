<?php

/**
 * Notification 并发测试的工作进程：独立连接 PostgreSQL / Redis，执行指定动作并输出一行 JSON。
 *
 * 支持动作：
 * - like：并发点赞同一罐头，验证通知表最多落一行且无报错
 * - read_all：并发执行 markAllRead，验证条件 UPDATE 仅一方产生变更任务
 * - mark_read：并发执行 markRead，验证多端同时标已读幂等
 */

declare(strict_types=1);

use app\Modules\Can\Service\LikeService;
use app\Modules\Notification\Service\NotificationService;
use support\Container;
use tests\Support\HttpKernel;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

HttpKernel::boot();

$job = json_decode((string) getenv('NOTIFICATION_WORKER_JOB'), true, 512, JSON_THROW_ON_ERROR);
$startAt = (float) getenv('NOTIFICATION_WORKER_START_AT');
while (microtime(true) < $startAt) {
    usleep(1000);
}

try {
    $action = (string) ($job['action'] ?? '');
    match ($action) {
        'like' => Container::get(LikeService::class)->like((string) $job['user_id'], (string) $job['can_id']),
        'read_all' => Container::get(NotificationService::class)->markAllRead((string) $job['user_id']),
        'mark_read' => Container::get(NotificationService::class)->markRead((string) $job['user_id'], (array) $job['ids']),
        default => throw new InvalidArgumentException("未知动作: $action"),
    };
    $output = ['ok' => true];
} catch (Throwable $e) {
    $output = ['ok' => false, 'error' => $e::class, 'message' => $e->getMessage()];
}

/** @noinspection PhpUnhandledExceptionInspection 编码失败应使测试工作进程失败。 */
echo json_encode($output, JSON_THROW_ON_ERROR), "\n";
