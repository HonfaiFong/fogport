#!/usr/bin/env php
<?php
chdir(__DIR__);
require_once __DIR__ . '/vendor/autoload.php';

/**
 * 生产配置预检（只在真正会启动 Worker 的 start / restart 执行一次）：
 * APP_ENV=production 且配置无效时，在进入 Workerman 主循环之前以非零状态退出——
 * 否则守卫只在每个子进程内拒绝，主进程会不断重启失败子进程，容器表现为 running
 * 的假就绪。
 *
 * 非启动命令（status / stop / reload / connections 等）不加载 .env 与全量业务配置，
 * 直接读取不依赖 dotenv 的 config/app.php（时区）与 config/server.php（pid_file、
 * status_file、log_file、stdout_file、stop_timeout）并交由 Workerman::runAll()
 * 原生命令解析管理实例，确保即使 .env 随后损坏或不再合规，运行中的主实例仍可被
 * 正常查询、重载与停止，且不会透出任何配置原文。
 *
 * 输出纪律：守卫的字段级清单确认不含配置值，可原样输出；除此之外的解析 / 加载
 * 失败（如 .env 格式错误，异常原文可能带出配置内容）只输出固定诊断文本。
 * 子进程内的 bootstrap 校验（config/bootstrap.php）与 webman CLI 的校验保持不变。
 */
$command = '';
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (in_array($arg, ['start', 'stop', 'restart', 'reload', 'status', 'connections'], true)) {
        $command = $arg;
        break;
    }
}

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

    /** @noinspection PhpUnhandledExceptionInspection 启动异常由 PHP CLI 输出并返回失败。 */
    support\App::run();
    return;
}

$appConfigFile = config_path('app.php');
$appConfig = is_file($appConfigFile) ? require $appConfigFile : [];
if ($timezone = $appConfig['default_timezone'] ?? '') {
    date_default_timezone_set($timezone);
}

$serverConfig = require config_path('server.php');
Workerman\Worker::$pidFile = $serverConfig['pid_file'];
Workerman\Worker::$stdoutFile = $serverConfig['stdout_file'];
Workerman\Worker::$logFile = $serverConfig['log_file'];
Workerman\Worker::$eventLoopClass = $serverConfig['event_loop'] ?? '';
if (property_exists(Workerman\Worker::class, 'statusFile')) {
    Workerman\Worker::$statusFile = $serverConfig['status_file'] ?? '';
}
if (property_exists(Workerman\Worker::class, 'stopTimeout')) {
    Workerman\Worker::$stopTimeout = $serverConfig['stop_timeout'] ?? 2;
}
Workerman\Worker::runAll();
