<?php

declare(strict_types=1);

namespace app\Modules\Can\Enum;

/**
 * 跨海发现流排序/筛选模式（M8）。
 */
enum DiscoveryMode: string
{
    case Latest = 'latest';
    case Unanswered = 'unanswered';
}
