#!/usr/bin/env php
<?php
chdir(__DIR__);
require_once __DIR__ . '/vendor/autoload.php';

/**
 * 生产配置预检（主进程 fork 之前执行一次）：
 * APP_ENV=production 且配置无效时，在这里以非零状态直接退出，
 * 不进入 Workerman 主循环——否则守卫只在每个子进程内拒绝、
 * 主进程会不断重启失败的子进程，容器表现为 running 的假就绪。
 * 子进程内的 bootstrap 校验（config/bootstrap.php）保持不变；
 * CLI 入口（webman 脚本经 support/bootstrap.php）的校验同样保持。
 */
try {
    if (class_exists(Dotenv\Dotenv::class) && is_file(__DIR__ . '/.env')) {
        Dotenv\Dotenv::createUnsafeMutable(__DIR__)->load();
    }
    Webman\Config::clear();
    Webman\Config::load(config_path(), ['route', 'container']);
    app\bootstrap\ProductionGuard::start(null);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);

    exit(1);
}

/** @noinspection PhpUnhandledExceptionInspection 启动异常由 PHP CLI 输出并返回失败。 */
support\App::run();
