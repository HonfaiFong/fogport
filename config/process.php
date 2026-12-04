<?php
/**
 * HTTP、双优先级队列消费池、Crontab 与 Monitor 统一使用 Event 驱动。
 * 单机 WebSocket 由 webman/push 插件启动（固定 1 进程）。
 * 慢 I/O 与高时效推送各用独立队列和进程池。
 *
 * 进程数可经环境变量调整（留空用默认值，须为正整数）：
 * HTTP_WORKER_COUNT（默认 4）、QUEUE_FAST_CONSUMER_COUNT / QUEUE_SLOW_CONSUMER_COUNT（默认各 1）。
 * WS 与 Crontab 固定 1 进程。文档按实际启用项统计进程，见 README「进程模型」。
 */

use support\Log;
use support\Request;
use app\process\Http;
use Workerman\Events\Event;

global $argv;

// 正整数环境变量：非法值一律回退默认
$positiveInt = static function (string $key, int $default): int {
    $value = filter_var(env($key, $default), FILTER_VALIDATE_INT);

    return $value === false || $value < 1 ? $default : $value;
};

// 生产环境关闭 Monitor 文件热重载（启动守卫另行校验 APP_ENV=production 下的调试开关）
$isProduction = (string) env('APP_ENV', 'local') === 'production';

return [
    // 主 HTTP 服务：高频 CRUD，保持 Event 驱动
    'webman' => [
        'handler' => Http::class,
        'listen' => 'http://0.0.0.0:8787',
        'count' => $positiveInt('HTTP_WORKER_COUNT', 4),
        'user' => '',
        'group' => '',
        'reusePort' => false,
        'eventLoop' => Event::class,
        'context' => [],
        'constructor' => [
            'requestClass' => Request::class,
            'logger' => Log::channel(),
            'appPath' => app_path(),
            'publicPath' => public_path()
        ]
    ],

    // 高时效性推送队列：离线 Push 要求秒级送达，独立进程池 + Event 驱动。
    // 推送本身是无阻塞的 HTTP 调用且量级可控，不需要协程化，用 Event 更轻。
    'consumer_fast' => [
        'handler' => Webman\RedisQueue\Process\Consumer::class,
        'enable' => filter_var(env('QUEUE_FAST_ENABLED', false), FILTER_VALIDATE_BOOL),
        'count' => $positiveInt('QUEUE_FAST_CONSUMER_COUNT', 1),
        'eventLoop' => Event::class,
        'constructor' => [
            'consumer_dir' => base_path() . '/app/queue/redis/fast'
        ]
    ],

    // 慢 I/O 队列：三方内容机审、RustFS 媒体清理，通过独立进程池隔离外部调用超时。
    'consumer_slow' => [
        'handler' => Webman\RedisQueue\Process\Consumer::class,
        'enable' => filter_var(env('QUEUE_SLOW_ENABLED', false), FILTER_VALIDATE_BOOL),
        'count' => $positiveInt('QUEUE_SLOW_CONSUMER_COUNT', 1),
        'eventLoop' => Event::class,
        'constructor' => [
            'consumer_dir' => base_path() . '/app/queue/redis/slow'
        ]
    ],

    // 定时任务：每日清理失效会话，每小时逐海先恢复再修剪捞罐池
    'crontab' => [
        'handler' => app\process\Crontab::class,
        'count' => 1,
        'eventLoop' => Event::class,
    ],

    // File update detection and automatic reload
    'monitor' => [
        'handler' => app\process\Monitor::class,
        'enable' => !$isProduction,
        'reloadable' => false,
        'eventLoop' => Event::class,
        'constructor' => [
            'monitorDir' => array_merge([
                app_path(),
                config_path(),
                base_path() . '/process',
                base_path() . '/support',
                base_path() . '/resource',
                base_path() . '/.env',
            ], glob(base_path() . '/plugin/*/app'), glob(base_path() . '/plugin/*/config'), glob(base_path() . '/plugin/*/api')),
            'monitorExtensions' => [
                'php', 'html', 'htm', 'env'
            ],
            'options' => [
                'enable_file_monitor' => !in_array('-d', $argv) && DIRECTORY_SEPARATOR === '/',
                'enable_memory_monitor' => DIRECTORY_SEPARATOR === '/',
            ]
        ]
    ]
];
