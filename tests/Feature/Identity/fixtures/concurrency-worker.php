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
$services = IdentityTestApp::services();

$startAt = (float) getenv('IDENTITY_WORKER_START_AT');
while (microtime(true) < $startAt) {
    usleep(1000);
}

try {
    $input = json_decode((string) getenv('IDENTITY_WORKER_INPUT'), true, 512, JSON_THROW_ON_ERROR);
    if ($input['action'] === 'consume') {
        $services['tickets']->consumeChallenge($input['challenge'], $input['purpose'] ?? 'login', $input['provider'] ?? 'wechat');
        $result = null;
    } else {
        $result = match ($input['action']) {
            'refresh' => $services['tokens']->refresh($input['refresh_token'])->toArray(),
            'register' => $services['auth']->register($input['ticket'], '1.0', '1.0'),
            'bind' => $services['account']->bind($input['user_id'], $input['sid'], 'wechat', $input['reauth'], $input['challenge'], 'alice'),
            'upsert_device' => $services['devices']->upsert($input['user_id'], $input['sid'], $input['platform'], $input['vendor'], $input['push_token'], $input['device_id']),
            'revoke_session' => $services['tokens']->revoke($input['user_id'], $input['sid']),
            default => throw new InvalidArgumentException("未知动作 {$input['action']}"),
        };
    }
    $output = ['ok' => true, 'result' => $result];
} catch (BusinessException $e) {
    $output = ['ok' => false, 'code' => $e->getCode()];
} catch (Throwable $e) {
    $output = ['ok' => false, 'error' => $e::class, 'message' => $e->getMessage()];
}

/** @noinspection PhpUnhandledExceptionInspection 编码失败应使测试工作进程失败。 */
echo json_encode($output, JSON_THROW_ON_ERROR), "\n";
