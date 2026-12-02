<?php

/**
 * 共鸣并发测试的工作进程：独立连接 PostgreSQL / Redis，执行一次点赞并输出一行 JSON。
 *
 * 由 LikeApiTest 通过 proc_open 并行拉起；输入来自环境变量 CAN_WORKER_JOB（JSON）。
 * 所有进程先等到 CAN_WORKER_START_AT（Unix 微秒时间戳）再动手，保证同一用户对同一罐头的
 * 两次点赞真正同时竞争——复合主键 (can_id, user_id) 兜底去重，唯一约束冲突按幂等成功处理。
 */

declare(strict_types=1);

use app\Modules\Can\Service\LikeService;
use support\Container;
use tests\Support\HttpKernel;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

HttpKernel::boot();

$job = json_decode((string) getenv('CAN_WORKER_JOB'), true, 512, JSON_THROW_ON_ERROR);
$startAt = (float) getenv('CAN_WORKER_START_AT');
while (microtime(true) < $startAt) {
    usleep(1000);
}

try {
    Container::get(LikeService::class)->like((string) $job['user_id'], (string) $job['can_id']);
    $output = ['ok' => true];
} catch (Throwable $e) {
    $output = ['ok' => false, 'error' => $e::class, 'message' => $e->getMessage()];
}

/** @noinspection PhpUnhandledExceptionInspection 编码失败应使测试工作进程失败。 */
echo json_encode($output, JSON_THROW_ON_ERROR), "\n";
