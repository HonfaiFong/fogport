<?php

namespace app\support;

use JsonException;
use app\exception\ErrorCode;
use support\Request;
use support\Response;
use stdClass;

/**
 * 统一成功响应封装（PROJECT_SPEC.md 7.1）。
 *
 * 失败响应统一由 app\exception\Handler 生成，这里只负责 code = 0 的成功信封，
 * 保证两条路径输出同一套 code / message / trace_id / data 结构。
 */
final class ApiResponse
{
    /** @throws JsonException */
    public static function ok(Request $request, mixed $data = null, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode([
            'code' => ErrorCode::SUCCESS,
            'message' => 'ok',
            'trace_id' => (string) $request->header('x-trace-id', ''),
            'data' => $data ?? new stdClass(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * 204 无内容（注销等）。空 body 无法携带 trace_id，改用响应头回传，便于日志串联。
     */
    public static function noContent(Request $request): Response
    {
        return new Response(204, ['X-Trace-Id' => (string) $request->header('x-trace-id', '')]);
    }
}
