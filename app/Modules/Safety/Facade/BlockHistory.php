<?php

declare(strict_types=1);

namespace app\Modules\Safety\Facade;

use app\Modules\Safety\Model\BlockRevision;

final class BlockHistory
{
    public static function key(string $a, string $b): string
    {
        $pair = [strtolower($a), strtolower($b)];
        sort($pair, SORT_STRING);

        return hash('sha256', implode('|', $pair));
    }

    public static function current(string $a, string $b): ?string
    {
        return BlockRevision::query()->whereKey(self::key($a, $b))->value('revision');
    }
}
