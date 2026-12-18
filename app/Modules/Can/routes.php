<?php

use app\middleware\AuthMiddleware;
use app\middleware\RateLimitMiddleware;
use app\Modules\Can\Controller\CanController;
use app\Modules\Can\Controller\CommentController;
use app\Modules\Can\Controller\DiscoveryController;
use app\Modules\Can\Controller\LikeController;
use app\Modules\Can\Controller\MyContentController;
use app\Modules\Can\Controller\SeaController;
use Webman\Route;

/**
 * Can 模块路由（前缀 /v1）。
 *
 * 全部需要登录态；发布 / 评论 / 共鸣按用户限流（键 fogport:rl:sliding:can.{scene}:user:{userId}）。
 * 海列表与详情 / 删除复用通用读路径，暂不单独限流。
 */

Route::group('/v1', static function (): void {
    Route::get('/seas', [SeaController::class, 'index'])->middleware([new AuthMiddleware()]);

    Route::group('/cans', static function (): void {
        Route::post('', [CanController::class, 'store'])->middleware([new RateLimitMiddleware('can.can')]);
        Route::post('/pick', [CanController::class, 'pick'])->middleware([new RateLimitMiddleware('can.pick')]);
        Route::get('', [CanController::class, 'index']);
        Route::get('/{canId}/media/{mediaId}', [CanController::class, 'media']);
        Route::get('/{canId}', [CanController::class, 'show']);
        Route::delete('/{canId}', [CanController::class, 'destroy']);

        Route::post('/{canId}/comments', [CommentController::class, 'store'])->middleware([new RateLimitMiddleware('can.comment')]);
        Route::get('/{canId}/comments', [CommentController::class, 'index']);
        Route::get('/{canId}/comments/context-page', [CommentController::class, 'contextPage']);
        Route::get('/{canId}/comments/{commentId}/context', [CommentController::class, 'context']);
        Route::post('/{canId}/like', [LikeController::class, 'store'])->middleware([new RateLimitMiddleware('can.like')]);
        Route::delete('/{canId}/like', [LikeController::class, 'destroy'])->middleware([new RateLimitMiddleware('can.like')]);
    })->middleware([new AuthMiddleware()]);

    // 跨海发现流（M8）：纯只读聚合，暂不单独限流
    Route::group('/discovery', static function (): void {
        Route::get('/cans', [DiscoveryController::class, 'cans']);
    })->middleware([new AuthMiddleware()]);

    Route::group('/me', static function (): void {
        Route::get('/cans', [MyContentController::class, 'cans']);
        Route::get('/comments', [MyContentController::class, 'comments']);
        Route::get('/likes', [MyContentController::class, 'likes']);
    })->middleware([new AuthMiddleware()]);
});
