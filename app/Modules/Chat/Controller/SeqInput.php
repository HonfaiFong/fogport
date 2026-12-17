<?php

declare(strict_types=1);

namespace app\Modules\Chat\Controller;

use app\exception\BusinessException;
use app\exception\ErrorCode;

/**
 * Chat 的 seq / 已读水位入参契约：JSON 与查询串一律用合法十进制字符串
 * （JS Number 不安全承载 PG BIGINT），范围收敛到 PG BIGINT。
 */
final class SeqInput
{
    /** PG BIGINT 上界的十进制表示（19 位）；PHP int 为 64 位，可无损承载 */
    private const string BIGINT_MAX = '9223372036854775807';

    /**
     * @throws BusinessException 形状或范围非法时 400
     */
    public static function parse(string $raw, string $field): int
    {
        if (preg_match('/\A[0-9]{1,19}\z/', $raw) !== 1
            || (strlen($raw) === 19 && strcmp($raw, self::BIGINT_MAX) > 0)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, "参数 $field 缺失或格式错误", 400);
        }

        return (int) $raw;
    }

    /**
     * 严格正整数变体（消息 seq 等恒 >= 1 的定位标识）：'0' 形状合法但越界，直接 400 而非误查库 404。
     *
     * @throws BusinessException 形状或范围非法时 400
     */
    public static function parsePositive(string $raw, string $field): int
    {
        $value = self::parse($raw, $field);
        if ($value < 1) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, "参数 $field 缺失或格式错误", 400);
        }

        return $value;
    }
}
