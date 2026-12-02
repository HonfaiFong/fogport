<?php

namespace app\exception;

use app\support\TraceId;
use support\exception\NotFoundException;
use support\Log;
use Throwable;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\Exception\ExceptionHandler;
use stdClass;

/**
 * 全局异常处理器。
 *
 * 统一把异常转换为 PROJECT_SPEC.md 7.1 约定的响应格式：
 *   { "code": 0, "message": "ok", "trace_id": "019a...", "data": {} }
 *
 * 安全要求：
 * - 生产环境绝不透出堆栈与原始异常消息（防内部结构泄漏）
 * - trace_id 由 TraceIdMiddleware 写入请求头，便于日志串联
 */
class Handler extends ExceptionHandler
{
    /** 业务异常属于可预期失败，不记录 error 级日志 */
    public $dontReport = [
        BusinessException::class,
    ];

    public function render(Request $request, Throwable $exception): Response
    {
        // 无匹配路由：框架的 render() 依赖已移除的 translation 组件，且对 JSON 请求返回 HTTP 200 + 另一套信封，
        // 这里直接按统一信封输出真实的 404。回退路径不经过全局中间件，需要校验或生成 trace_id。
        if ($exception instanceof NotFoundException) {
            $traceId = TraceId::resolve($request->header('x-trace-id'));

            return $this->json(ErrorCode::NOT_FOUND, '资源不存在', $traceId, 404)->header('X-Trace-Id', $traceId);
        }

        $traceId = (string) $request->header('x-trace-id', '');

        // 其余异常若自带 render()（自定义业务异常），尊重其渲染结果。
        if (method_exists($exception, 'render') && ($response = $exception->render($request))) {
            return $response;
        }

        if ($exception instanceof BusinessException) {
            return $this->json($exception->getCode(), $exception->getMessage(), $traceId, $exception->getHttpStatus());
        }

        // 未预期异常：记录完整堆栈，但只向客户端返回安全提示
        Log::error('Unhandled exception', [
            'trace_id' => $traceId,
            'exception' => (string) $exception,
            'path' => $request->path(),
        ]);

        $message = $this->debug
            ? $exception->getMessage()
            : '服务器内部错误，请稍后重试';

        return $this->json(ErrorCode::INTERNAL_ERROR, $message, $traceId, 500);
    }

    private function json(int $code, string $message, string $traceId, int $httpStatus): Response
    {
        return new Response($httpStatus, ['Content-Type' => 'application/json'], json_encode([
            'code' => $code,
            'message' => $message,
            'trace_id' => $traceId,
            'data' => new stdClass(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
