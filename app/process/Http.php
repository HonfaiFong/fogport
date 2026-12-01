<?php

namespace app\process;

use Webman\App;
use Workerman\Coroutine;

/**
 * HTTP 进程内核。
 *
 * HTTP Worker 仍按 PROJECT_SPEC.md 2.3 使用 Event（libevent）事件循环，但 webman 在该循环下以同步回调
 * 处理请求：控制器必须同步返回 Response。第三方登录需要在本进程内等待微信 / QQ 换取 openid，
 * 为了不阻塞 Worker，这里把每个请求的处理放进一个原生 Fiber 协程：
 * - PDO、phpredis 等同步 I/O 的行为不变，不会在语句或事务中途切换；
 * - 唯一的挂起点是 workerman/http-client 的上游调用（协程模式下让出事件循环，响应到达后再恢复）；
 * - support\Context 按 Fiber 隔离，请求结束后随协程销毁。
 */
class Http extends App
{
    public function onMessage($connection, $request): void
    {
        Coroutine::create(function () use ($connection, $request): void {
            parent::onMessage($connection, $request);
        });
    }
}