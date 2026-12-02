<?php

declare(strict_types=1);

namespace app\support\Http;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use JsonException;
use Ramsey\Uuid\Uuid;
use stdClass;
use support\Request;

final class JsonInput
{
    private const string CONTROL_CHARS = '/[\x00-\x1F\x7F]/';

    public static function body(Request $request): array
    {
        $mediaType = strtolower(trim(explode(';', $request->header('content-type', ''), 2)[0]));
        if ($mediaType !== 'application/json' && !preg_match('~^application/[\w.+-]+\+json$~', $mediaType)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '请求体必须使用 application/json', 400);
        }

        try {
            $decoded = json_decode($request->rawBody(), false, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '请求体不是合法的 JSON', 400);
        }
        // 保留对象类型直到完成校验，以区分空对象与空列表。
        if (!$decoded instanceof stdClass) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '请求体必须是 JSON 对象', 400);
        }

        return (array) $decoded;
    }

    public static function rejectUnknownFields(array $body, array $allowed): void
    {
        if (array_diff(array_keys($body), $allowed) !== []) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '存在不允许提交的字段', 400);
        }
    }

    public static function requireString(array $body, string $field, int $maxLength): string
    {
        $value = $body[$field] ?? null;
        if (!is_string($value) || $value === '' || mb_strlen($value) > $maxLength || preg_match(self::CONTROL_CHARS, $value)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, "参数 $field 缺失或格式错误", 400);
        }

        return $value;
    }

    public static function requireUuid(array $body, string $field): string
    {
        $value = $body[$field] ?? null;
        if (!is_string($value) || strlen($value) !== 36 || !Uuid::isValid($value)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, "参数 $field 缺失或格式错误", 400);
        }

        return $value;
    }
}
