<?php

declare(strict_types=1);

namespace app\support;

use InvalidArgumentException;

final class HmacSigner
{
    public static function sha256(string $payload, string $secret): string
    {
        if (strlen($secret) < 32) {
            throw new InvalidArgumentException('HMAC 密钥至少需要 32 字节');
        }

        return hash_hmac('sha256', $payload, $secret);
    }

    /** 单帖身份标识。同一用户在不同帖子使用不同标识。 */
    public static function scopedToken(string $canId, string $userId, string $secret): string
    {
        return substr(self::sha256("$canId:$userId", $secret), 0, 16);
    }
}
