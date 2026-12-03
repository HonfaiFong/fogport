<?php

declare(strict_types=1);

namespace app\bootstrap;

use RuntimeException;

/**
 * 生产守卫拒绝启动的专用异常：消息只含字段级清单，确认不含任何配置值
 * （密钥只出现变量名与规则描述），start.php 预检据此决定可否原样输出。
 */
final class ProductionGuardException extends RuntimeException
{
}
