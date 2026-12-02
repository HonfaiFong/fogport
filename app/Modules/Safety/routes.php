<?php

use app\middleware\AuthMiddleware;
use app\middleware\RateLimitMiddleware;
use app\Modules\Safety\Controller\BlockController;
use app\Modules\Safety\Controller\ReportController;
use Webman\Route;

/**
 * Safety 模块路由（前缀 /v1）。
 *
 * 全部需要登录态；block / report 场景按用户限流（RateLimitMiddleware 第 3、4 参把
 * 配置组与键前缀切到 safety，最终键 fogport:rl:sliding:safety:{scene}:user:{userId}）。
 */

$rateLimit = static fn (string $scene, string $keyMode = 'user'): RateLimitMiddleware => new RateLimitMiddleware($scene, $keyMode, 'safety', 'safety');

Route::group('/v1', static function () use ($rateLimit): void {
    Route::group('/blocks', static function () use ($rateLimit): void {
        Route::post('/by-target', [BlockController::class, 'store'])->middleware([$rateLimit('block')]);
        Route::get('', [BlockController::class, 'index']);
        Route::delete('/{blockId}', [BlockController::class, 'destroy'])->middleware([$rateLimit('block')]);
    })->middleware([new AuthMiddleware()]);

    Route::post('/reports', [ReportController::class, 'store'])->middleware([new AuthMiddleware(), $rateLimit('report')]);
});
