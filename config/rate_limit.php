<?php

// 精确滑动窗口（秒）。按用户计数的路由须先完成认证。
return [
    'identity' => [
        'challenge' => ['by' => 'ip', 'limit' => 30, 'window' => 60],
        'exchange' => ['by' => 'ip', 'limit' => 20, 'window' => 60],
        'register' => ['by' => 'ip', 'limit' => 10, 'window' => 60],
        'refresh' => ['by' => 'ip', 'limit' => 60, 'window' => 60],
        'account_exchange' => ['by' => 'user', 'limit' => 20, 'window' => 60],
    ],
    'safety' => [
        'block' => ['by' => 'user', 'limit' => 30, 'window' => 60],
        'report' => ['by' => 'user', 'limit' => 20, 'window' => 60],
    ],
    'can' => [
        'can' => ['by' => 'user', 'limit' => 10, 'window' => 60],
        'comment' => ['by' => 'user', 'limit' => 30, 'window' => 60],
        'like' => ['by' => 'user', 'limit' => 60, 'window' => 60],
        'pick' => ['by' => 'user', 'limit' => 30, 'window' => 60],
    ],
    'media' => ['upload' => ['by' => 'user', 'limit' => 20, 'window' => 60]],
    'chat' => [
        'flash_status' => ['by' => 'user', 'limit' => 60, 'window' => 60],
        'flash' => ['by' => 'user', 'limit' => 10, 'window' => 60],
        'create' => ['by' => 'user', 'limit' => 10, 'window' => 60],
        'send' => ['by' => 'user', 'limit' => 60, 'window' => 60],
        'push_auth' => ['by' => 'user', 'limit' => 30, 'window' => 60],
    ],
];
