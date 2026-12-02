<?php

namespace app\Modules\Can\Controller;

use app\Modules\Can\Model\Sea;
use app\Modules\Can\Presenter\SeaPresenter;
use app\support\ApiResponse;
use support\Request;
use support\Response;

/**
 * 情绪之海列表：需要登录态，输出板块元数据与顶部雷区预警文案。
 */
final class SeaController
{
    public function index(Request $request): Response
    {
        $seas = Sea::query()->ordered()->get();

        return ApiResponse::ok($request, SeaPresenter::renderMany($seas));
    }
}
