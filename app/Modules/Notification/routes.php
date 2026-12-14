<?php

use app\middleware\AuthMiddleware;
use app\Modules\Notification\Controller\NotificationController;
use Webman\Route;

/**
 * Notification 模块路由（前缀 /v1）。
 *
 * 全部需要登录态，收件人始终取自登录态。
 */
Route::group('/v1/notifications', static function (): void {
    Route::get('', [NotificationController::class, 'index']);
    Route::get('/unread-count', [NotificationController::class, 'unreadCount']);
    Route::post('/read', [NotificationController::class, 'read']);
    Route::post('/read-all', [NotificationController::class, 'readAll']);
})->middleware([new AuthMiddleware()]);
