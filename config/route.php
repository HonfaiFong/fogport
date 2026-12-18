<?php


// 业务路由按模块聚合加载（前缀 /v1）。
// 用 require 而非 require_once：Route::load() 重建路由表时会重新执行本文件，模块路由必须随之重新注册。
require __DIR__ . '/../app/Modules/Identity/routes.php';
require __DIR__ . '/../app/Modules/Safety/routes.php';
require __DIR__ . '/../app/Modules/Media/routes.php';
require __DIR__ . '/../app/Modules/Can/routes.php';
require __DIR__ . '/../app/Modules/Chat/routes.php';
require __DIR__ . '/../app/Modules/Notification/routes.php';
