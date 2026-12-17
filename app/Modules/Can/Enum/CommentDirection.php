<?php

declare(strict_types=1);

namespace app\Modules\Can\Enum;

/**
 * 评论精准定位上下文单侧翻页方向（M8）。
 */
enum CommentDirection: string
{
    case Older = 'older';
    case Newer = 'newer';
}
