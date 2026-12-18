<?php

declare(strict_types=1);

use app\middleware\AuthMiddleware;
use app\middleware\RateLimitMiddleware;
use app\Modules\Media\Controller\MediaController;
use Webman\Route;

Route::group('/v1/media', static function (): void {
    Route::post('/presign', [MediaController::class, 'presign'])->middleware([new RateLimitMiddleware('media.upload')]);
    Route::post('/{id}/complete', [MediaController::class, 'complete']);
    Route::get('/{id}', [MediaController::class, 'status']);
})->middleware([new AuthMiddleware()]);
