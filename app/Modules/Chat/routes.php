<?php

use app\middleware\AuthMiddleware;
use app\middleware\RateLimitMiddleware;
use app\Modules\Chat\Controller\ConversationController;
use app\Modules\Chat\Controller\MessageController;
use app\Modules\Chat\Controller\PushAuthController;
use Webman\Route;

/**
 * Chat 模块路由（前缀 /v1）。
 *
 * 全部需要登录态；建聊 / 发送按用户限流（键 fogport:rl:sliding:chat:{scene}:user:{userId}）。
 * 列表 / 消息拉取 / 已读 / 亮相复用通用读写路径，暂不单独限流。
 */

$rateLimit = static fn (string $scene): RateLimitMiddleware => new RateLimitMiddleware($scene, 'user', 'chat', 'chat');

Route::post('/v1/push/auth', [PushAuthController::class, 'auth'])
    ->middleware([new AuthMiddleware(), new RateLimitMiddleware('push_auth', 'user')]);

Route::group('/v1/conversations', static function () use ($rateLimit): void {
    Route::post('/from-content', [ConversationController::class, 'store'])->middleware([$rateLimit('create')]);
    Route::get('', [ConversationController::class, 'index']);
    // 静态路径先于 {conversationId} 动态资源路径注册（未读汇总 / 置顶列表）
    Route::get('/unread-count', [ConversationController::class, 'unreadCount']);
    Route::get('/pinned', [ConversationController::class, 'pinned']);

    Route::group('/{conversationId}', static function () use ($rateLimit): void {
        Route::get('/messages', [MessageController::class, 'index']);
        Route::post('/messages', [MessageController::class, 'store'])->middleware([$rateLimit('send')]);
        Route::post('/messages/{seq}/recall', [MessageController::class, 'recall']);
        Route::post('/read', [MessageController::class, 'read']);
        Route::post('/reveal', [MessageController::class, 'reveal']);
        Route::patch('/preferences', [ConversationController::class, 'preferences']);
    });
})->middleware([new AuthMiddleware()]);
