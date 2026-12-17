<?php

declare(strict_types=1);

namespace app\Modules\Can\Controller;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use support\Request;

/**
 * 海列表 / 评论列表 / 发现流 / 评论定位共用的查询入参解析。
 *
 * - limitAndCursor：维持 M4 / M7 / Chat 既有契约（limit 缺省 20、非整数 400、范围由调用方收敛；
 *   cursor 空串按缺省处理，非字符串 400）；
 * - positiveInt / optionalPositiveInt / optionalCursor：供严格范围接口（M8 发现流、评论定位等）
 *   在入口直接校验正整数上下界与可选游标，越界或类型非法一律 400。
 */
final class ListQuery
{
    /**
     * @return array{limit: int, cursor: ?string}
     *
     * @throws BusinessException limit / cursor 错误输入时 400
     */
    public static function limitAndCursor(Request $request): array
    {
        $limitParam = $request->get('limit');
        $limit = 20;
        if ($limitParam !== null) {
            $limit = filter_var($limitParam, FILTER_VALIDATE_INT);
            if ($limit === false) {
                throw new BusinessException(ErrorCode::INVALID_PARAM, '参数 limit 缺失或格式错误', 400);
            }
        }

        return ['limit' => $limit, 'cursor' => self::optionalCursor($request)];
    }

    /**
     * 严格解析可选正整数查询参数：缺省取默认值；出现但不是合法整数或越界一律 400。
     *
     * @throws BusinessException
     */
    public static function positiveInt(Request $request, string $field, int $default, int $max): int
    {
        return self::optionalPositiveInt($request, $field, $max) ?? $default;
    }

    /**
     * 严格解析可空正整数查询参数：缺省返回 null；出现但不是合法整数或不在 1..$max 一律 400。
     *
     * @throws BusinessException
     */
    public static function optionalPositiveInt(Request $request, string $field, int $max): ?int
    {
        $param = $request->get($field);
        if ($param === null) {
            return null;
        }
        $parsed = filter_var($param, FILTER_VALIDATE_INT);
        if ($parsed === false || $parsed < 1 || $parsed > $max) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, "参数 $field 缺失或格式错误", 400);
        }

        return $parsed;
    }

    /**
     * 可选游标参数：缺省或空串返回 null，非字符串（如 cursor[]=x）400；内容交给 KeysetCursor 校验。
     *
     * @throws BusinessException
     */
    public static function optionalCursor(Request $request): ?string
    {
        $cursor = $request->get('cursor');
        if ($cursor !== null && !is_string($cursor)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '参数 cursor 缺失或格式错误', 400);
        }

        return $cursor === '' ? null : $cursor;
    }
}
