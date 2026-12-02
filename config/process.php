<?php
/**
 * HTTP、双优先级队列消费池、Crontab 与 Monitor 统一使用 Event 驱动。
 * 单机 WebSocket 由 webman/push 插件启动。
 * 慢 I/O 与高时效推送各用独立队列和进程池。
 */

use support\Log;
use support\Request;
use app\process\Http;
use Workerman\Events\Event;

global $argv;

return [
    // 主 HTTP 服务：高频 CRUD，保持 Event 驱动
    'webman' => [
        'handler' => Http::class,
        'listen' => 'http://0.0.0.0:8787',
        'count' => cpu_count() * 4,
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
        'count' => 4,
        'eventLoop' => Event::class,
        'constructor' => [
            'consumer_dir' => base_path() . '/app/queue/redis/fast'
        ]
    ],

    // 慢 I/O 队列：三方内容机审、RustFS 媒体清理，通过独立进程池隔离外部调用超时。
    'consumer_slow' => [
        'handler' => Webman\RedisQueue\Process\Consumer::class,
        'enable' => filter_var(env('QUEUE_SLOW_ENABLED', false), FILTER_VALIDATE_BOOL),
        'count' => 4,
        'eventLoop' => Event::class,
        'constructor' => [
            'consumer_dir' => base_path() . '/app/queue/redis/slow'
        ]
    ],

    // 定时任务：清理失效会话，预留捞罐池与闪聊队列清理
    'crontab' => [
        'handler' => app\process\Crontab::class,
        'count' => 1,
        'eventLoop' => Event::class,
    ],

    // File update detection and automatic reload
    'monitor' => [
        'handler' => app\process\Monitor::class,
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
