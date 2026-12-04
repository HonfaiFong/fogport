<?php

declare(strict_types=1);

namespace app\Modules\Can\Service;

use RuntimeException;

/**
 * 捞罐池重建换入结果未确认异常：向 Redis 发出换入（或空海清理）命令后，
 * 未收到服务端明确拒绝或成功确认（如网络断开、读超时或驱动未返回结果），
 * 无法判断 live 池是否已切换，应用与 CLI 必须报告「换入结果未确认」且不得承诺「旧池保留」。
 */
final class PoolSwapUncertainException extends RuntimeException
{
}
