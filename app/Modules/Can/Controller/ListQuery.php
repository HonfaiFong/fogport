<?php

declare(strict_types=1);

namespace app\Modules\Can\Controller;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use support\Request;

/**
 * 海列表 / 评论列表共用的分页入参解析。
 *
 * limit 缺省 20；出现但不是合法整数一律 400（数值范围由各 Service 收敛）；
 * cursor 必须是字符串（空串按缺省处理，交给 KeysetCursor 校验内容）。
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
        $cursor = $request->get('cursor');
        if ($cursor !== null && !is_string($cursor)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '参数 cursor 缺失或格式错误', 400);
        }

        return ['limit' => $limit, 'cursor' => $cursor === '' ? null : $cursor];
    }
}
