<?php

/**
 * 捞罐并发测试的工作进程：独立连接 PostgreSQL / Redis，执行一次 pick 并输出一行 JSON。
 *
 * 由 CanPoolTest 通过 proc_open 并行拉起；输入来自环境变量 CAN_WORKER_JOB（JSON：user_id / sea_id）。
 * 所有进程先等到 CAN_WORKER_START_AT（Unix 微秒时间戳）再动手，保证同一用户的多次捞取真正同时竞争
 * 同一批候选——单次 Lua 脚本原子认领，任何罐头最多被该用户的一个请求送出。
 */

declare(strict_types=1);

use app\Modules\Can\Service\CanPool;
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
    $item = Container::get(CanPool::class)->pick((string) $job['user_id'], (int) $job['sea_id']);
    $output = ['ok' => true, 'item_id' => $item === null ? null : $item['id']];
} catch (Throwable $e) {
    $output = ['ok' => false, 'error' => $e::class, 'message' => $e->getMessage()];
}

/** @noinspection PhpUnhandledExceptionInspection 编码失败应使测试工作进程失败。 */
echo json_encode($output, JSON_THROW_ON_ERROR), "\n";
