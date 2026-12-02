<?php

namespace app\middleware;

use app\support\TraceId;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * Trace ID：没有则生成 UUIDv7，写回请求头并回传响应头。
 *
 * Handler 读取请求头 x-trace-id 填充错误响应的 trace_id；成功响应由 ApiResponse 以同样方式读取。
 * 实例在进程内复用，本类不保存任何请求态。
 */
class TraceIdMiddleware implements MiddlewareInterface
{
    private const string HEADER = 'x-trace-id';

    public function process(Request $request, callable $handler): Response
    {
        $incoming = $request->header(self::HEADER);
        $traceId = TraceId::resolve($incoming);
        if ($traceId !== $incoming) {
            $request->setHeader(self::HEADER, $traceId);
        }

        return $handler($request)->header('X-Trace-Id', $traceId);
    }
}
