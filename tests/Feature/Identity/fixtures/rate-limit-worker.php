<?php

/**
 * 限流并发测试的工作进程：独立连接 Redis，执行一次 allow 并输出一行 JSON。
 *
 * 由 RateLimiterTest 通过 proc_open 并行拉起；输入来自环境变量 IDENTITY_WORKER_INPUT
 * （JSON：scene / key / limit / window）。所有进程先等到 IDENTITY_WORKER_START_AT
 * （Unix 微秒时间戳）再动手，保证多个独立连接真正同时竞争同一批名额——单次 Lua 脚本
 * 原子判定，名额最多被放行 limit 个请求。
 */

declare(strict_types=1);

require dirname(__DIR__, 4) . '/vendor/autoload.php';

use app\support\RateLimiter;
use tests\Support\IdentityTestApp;

IdentityTestApp::boot();

$startAt = (float) getenv('IDENTITY_WORKER_START_AT');
while (microtime(true) < $startAt) {
    usleep(1000);
}

try {
    $input = json_decode((string) getenv('IDENTITY_WORKER_INPUT'), true, 512, JSON_THROW_ON_ERROR);
    $allowed = (new RateLimiter(IdentityTestApp::redis()))
        ->allow((string) $input['scene'], (string) $input['key'], (int) $input['limit'], (int) $input['window']);
    $output = ['ok' => $allowed];
} catch (Throwable $e) {
    $output = ['ok' => false, 'error' => $e::class, 'message' => $e->getMessage()];
}

/** @noinspection PhpUnhandledExceptionInspection 编码失败应使测试工作进程失败。 */
echo json_encode($output, JSON_THROW_ON_ERROR), "\n";
