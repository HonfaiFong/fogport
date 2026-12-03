#!/usr/bin/env php
<?php
chdir(__DIR__);
require_once __DIR__ . '/vendor/autoload.php';

/**
 * 生产配置预检（只在真正会启动 Worker 的 start / restart 执行一次）：
 * APP_ENV=production 且配置无效时，在进入 Workerman 主循环之前以非零状态退出——
 * 否则守卫只在每个子进程内拒绝，主进程会不断重启失败子进程，容器表现为 running
 * 的假就绪。status / stop / reload 不启动 Worker，直接走框架原有命令路径，
 * 保证已运行实例仍可被管理（即使配置随后变得不可解析或不再合规）。
 *
 * 输出纪律：守卫的字段级清单确认不含配置值，可原样输出；除此之外的解析 / 加载
 * 失败（如 .env 格式错误，异常原文可能带出配置内容）只输出固定诊断文本。
 * 子进程内的 bootstrap 校验（config/bootstrap.php）与 webman CLI 的校验保持不变。
 */
$command = $argv[1] ?? '';
if (in_array($command, ['start', 'restart'], true)) {
    try {
        if (class_exists(Dotenv\Dotenv::class) && is_file(__DIR__ . '/.env')) {
            Dotenv\Dotenv::createUnsafeMutable(__DIR__)->load();
        }
        Webman\Config::clear();
        Webman\Config::load(config_path(), ['route', 'container']);
        app\bootstrap\ProductionGuard::start(null);
    } catch (app\bootstrap\ProductionGuardException $e) {
        // 字段级清单不含配置值，原样输出
        fwrite(STDERR, $e->getMessage() . PHP_EOL);

        exit(1);
    } catch (Throwable) {
        // 解析 / 加载失败的异常原文可能携带配置内容，只输出固定诊断
        fwrite(STDERR, "启动预检失败：无法解析或加载 .env / 配置（为避免泄露配置原文，详情不随命令输出），已中止启动。" . PHP_EOL);

        exit(1);
    }
}

/** @noinspection PhpUnhandledExceptionInspection 启动异常由 PHP CLI 输出并返回失败。 */
support\App::run();
