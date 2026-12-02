<?php

declare(strict_types=1);

namespace app\Modules\Can\Presenter;

use app\Modules\Can\Model\Sea;

/** 情绪之海列表的出站白名单：板块元数据 + 顶部雷区预警文案。 */
final class SeaPresenter
{
    /** @param iterable<Sea> $seas @return list<array> */
    public static function renderMany(iterable $seas): array
    {
        $views = [];
        foreach ($seas as $sea) {
            $views[] = [
                'id' => $sea->id,
                'slug' => $sea->slug,
                'name' => $sea->name,
                'warning_banner' => $sea->warning_banner,
                'allow_real_only' => $sea->allow_real_only,
                'sort_order' => $sea->sort_order,
            ];
        }

        return $views;
    }
}
