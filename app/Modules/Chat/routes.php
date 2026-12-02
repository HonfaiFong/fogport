<?php

use app\middleware\AuthMiddleware;
use app\middleware\RateLimitMiddleware;
use app\Modules\Chat\Controller\PushAuthController;
use Webman\Route;

Route::post('/v1/push/auth', [PushAuthController::class, 'auth'])
    ->middleware([new AuthMiddleware(), new RateLimitMiddleware('push_auth', 'user')]);
