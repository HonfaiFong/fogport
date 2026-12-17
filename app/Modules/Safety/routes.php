<?php

use app\middleware\AuthMiddleware;
use app\middleware\RateLimitMiddleware;
use app\Modules\Safety\Controller\BlockController;
use app\Modules\Safety\Controller\ReportController;
use Webman\Route;

/**
 * Safety 模块路由（前缀 /v1）。
 *
 * block / report 均按登录用户限流。
 */

Route::group('/v1', static function (): void {
    Route::group('/blocks', static function (): void {
        Route::post('/by-target', [BlockController::class, 'store'])->middleware([new RateLimitMiddleware('safety.block')]);
        Route::get('', [BlockController::class, 'index']);
        Route::delete('/{blockId}', [BlockController::class, 'destroy'])->middleware([new RateLimitMiddleware('safety.block')]);
    })->middleware([new AuthMiddleware()]);

    Route::post('/reports', [ReportController::class, 'store'])->middleware([new AuthMiddleware(), new RateLimitMiddleware('safety.report')]);
});
