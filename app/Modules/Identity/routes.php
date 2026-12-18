<?php

use app\middleware\AuthMiddleware;
use app\middleware\RateLimitMiddleware;
use app\Modules\Identity\Controller\AuthController;
use app\Modules\Identity\Controller\DeviceController;
use app\Modules\Identity\Controller\MeController;
use app\Modules\Identity\Controller\PersonaController;
use app\Modules\Identity\Controller\UserController;
use Webman\Route;

/**
 * Identity 模块路由（前缀 /v1）。
 *
 * 执行顺序：全局中间件 → 组中间件 → 路由自身中间件（按声明顺序）。
 * 因此需要登录态的组把 AuthMiddleware 放在组上，user 维度的限流放在具体路由上，才能拿到 userId。
 * 没有解绑接口：第三方绑定一经建立只能随账号注销一起删除。
 */

Route::group('/v1', static function (): void {
    // ---- 匿名入口 ----
    Route::post('/auth/social/challenges', [AuthController::class, 'challenge'])
        ->middleware([new AuthMiddleware(true), new RateLimitMiddleware('identity.challenge')]);
    Route::post('/auth/social/{provider}/login', [AuthController::class, 'socialLogin'])->middleware([new RateLimitMiddleware('identity.exchange')]);
    Route::post('/auth/register', [AuthController::class, 'register'])->middleware([new RateLimitMiddleware('identity.register')]);
    Route::post('/auth/refresh', [AuthController::class, 'refresh'])->middleware([new RateLimitMiddleware('identity.refresh')]);
    Route::post('/auth/deletion/requests', [AuthController::class, 'requestDeletion'])->middleware([new RateLimitMiddleware('identity.exchange')]);
    Route::post('/auth/deletion/confirm', [AuthController::class, 'confirmDeletion'])->middleware([new RateLimitMiddleware('identity.exchange')]);

    // ---- 需要登录态 ----
    Route::group('/auth', static function (): void {
        Route::post('/reauth/{provider}', [AuthController::class, 'reauth'])->middleware([new RateLimitMiddleware('identity.account_exchange')]);
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::post('/logout-all', [AuthController::class, 'logoutAll']);
    })->middleware([new AuthMiddleware()]);

    Route::group('/me', static function (): void {
        Route::get('', [MeController::class, 'show']);
        Route::patch('', [MeController::class, 'update']);
        Route::delete('', [MeController::class, 'destroy'])->middleware([new RateLimitMiddleware('identity.account_exchange')]);
        Route::get('/identities', [MeController::class, 'identities']);
        Route::post('/identities/{provider}', [MeController::class, 'bind'])->middleware([new RateLimitMiddleware('identity.account_exchange')]);
    })->middleware([new AuthMiddleware()]);

    Route::group('/personas', static function (): void {
        Route::get('', [PersonaController::class, 'index']);
        Route::post('', [PersonaController::class, 'store']);
        Route::patch('/{personaId}', [PersonaController::class, 'update']);
        Route::delete('/{personaId}', [PersonaController::class, 'destroy']);
    })->middleware([new AuthMiddleware()]);

    // 公开真身主页：双向拉黑、封禁、注销与非法 UUID 统一 404（防枚举）
    Route::group('/users', static function (): void {
        Route::get('/{userId}/avatar/{mediaId}', [UserController::class, 'avatar']);
        Route::get('/{userId}', [UserController::class, 'show']);
    })->middleware([new AuthMiddleware()]);

    Route::put('/devices/push-token', [DeviceController::class, 'upsert'])->middleware([new AuthMiddleware()]);
});
