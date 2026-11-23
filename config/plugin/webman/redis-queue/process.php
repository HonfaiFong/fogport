<?php
/**
 * 关闭插件自带的 consumer 进程。
 *
 * 原因：队列消费统一由 config/process.php 中声明的 consumer_fast / consumer_slow
 * 双进程池承担，两个进程池各扫各自的 consumer_dir，分别用 Event / Swoole 驱动。
 * 若此处再启用，会多出第三批消费者争抢同一队列，且事件循环驱动不一致，难以排查。
 */
return [
    'consumer' => [
        'handler' => Webman\RedisQueue\Process\Consumer::class,
        'enable' => false,
        'count' => 8,
        'constructor' => [
            'consumer_dir' => app_path() . '/queue/redis'
        ]
    ]
];