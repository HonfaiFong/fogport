<?php

namespace app\support;

final class TraceId
{
    public static function resolve(mixed $value): string
    {
        // 避免把任意内容写入响应头和日志。
        return is_string($value) && preg_match('/\A[0-9A-Za-z._-]{8,64}\z/', $value)
            ? $value
            : UuidV7::generate();
    }
}
