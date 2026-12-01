<?php

/**
 * 并发测试的工作进程：独立连接 PostgreSQL / Redis，执行一个动作并输出一行 JSON。
 *
 * 由 ConcurrencyTest 通过 proc_open 并行拉起；动作与参数来自环境变量 IDENTITY_WORKER_INPUT（JSON）。
 * 所有进程先等到 IDENTITY_WORKER_START_AT（Unix 微秒时间戳）再动手，保证真正同时命中数据库 / Redis。
 */

declare(strict_types=1);

require dirname(__DIR__, 4) . '/vendor/autoload.php';

use app\exception\BusinessException;
use tests\Support\IdentityTestApp;

IdentityTestApp::boot();
$input = json_decode((string) getenv('IDENTITY_WORKER_INPUT'), true, 512, JSON_THROW_ON_ERROR);
$services = IdentityTestApp::services();

$startAt = (float) getenv('IDENTITY_WORKER_START_AT');
while (microtime(true) < $startAt) {
    usleep(1000);
}

try {
    $result = match ($input['action']) {
        'refresh' => $services['tokens']->refresh($input['refresh_token'])->toArray(),
        'register' => $services['auth']->register($input['ticket'], '1.0', '1.0'),
        'consume' => $services['tickets']->consumeChallenge($input['challenge'], $input['purpose'] ?? 'login', $input['provider'] ?? 'wechat'),
        default => throw new InvalidArgumentException("未知动作 {$input['action']}"),
    };
    echo json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR), "\n";
} catch (BusinessException $e) {
    echo json_encode(['ok' => false, 'code' => $e->getCode()], JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e::class, 'message' => $e->getMessage()], JSON_THROW_ON_ERROR), "\n";
}
