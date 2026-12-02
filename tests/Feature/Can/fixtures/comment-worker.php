<?php

/**
 * 评论并发测试的工作进程：独立连接 PostgreSQL / Redis，以指定身份提交一条评论并输出一行 JSON。
 *
 * 由 CommentApiTest 通过 proc_open 并行拉起；输入来自环境变量 CAN_WORKER_JOB（JSON：
 * user_id / can_id / content / identity_mode / persona_id）。
 * 所有进程先等到 CAN_WORKER_START_AT（Unix 微秒时间戳）再动手，保证同一用户的两种合法身份
 * 真正同时竞争首评——父罐行锁 + 单帖身份锁串行，只允许一个身份成功。
 */

declare(strict_types=1);

use app\Modules\Can\Service\CommentService;
use app\exception\BusinessException;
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
    $view = Container::get(CommentService::class)->postComment(
        (string) $job['user_id'],
        (string) $job['can_id'],
        (string) $job['content'],
        (string) $job['identity_mode'],
        isset($job['persona_id']) ? (string) $job['persona_id'] : null,
    );
    $output = ['ok' => true, 'comment_id' => $view['id']];
} catch (BusinessException $e) {
    $output = ['ok' => false, 'code' => $e->getCode(), 'http_status' => $e->getHttpStatus()];
} catch (Throwable $e) {
    $output = ['ok' => false, 'error' => $e::class, 'message' => $e->getMessage()];
}

/** @noinspection PhpUnhandledExceptionInspection 编码失败应使测试工作进程失败。 */
echo json_encode($output, JSON_THROW_ON_ERROR), "\n";
