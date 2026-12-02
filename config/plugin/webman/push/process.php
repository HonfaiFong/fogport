<?php

use app\support\Realtime\PushServer;
use Workerman\Events\Event;

$push = config('plugin.webman.push.app');

if (!preg_match('~\Ahttp://127\.0\.0\.1:[0-9]{1,5}\z~', $push['api'])) {
    throw new RuntimeException('PUSH_API_LISTEN 必须使用 http://127.0.0.1:<port>');
}

return [
    'server' => [
        'handler' => PushServer::class,
        'enable' => $push['enable'] && $push['app_key'] !== '' && $push['app_secret'] !== '',
        'listen' => $push['websocket'],
        'count' => 1,
        'eventLoop' => Event::class,
        'reloadable' => false,
        'constructor' => [
            'api_listen' => $push['api'],
            'app_info' => [
                $push['app_key'] => [
                    'app_secret' => $push['app_secret'],
                    'channel_hook' => $push['channel_hook'],
                ],
            ],
        ],
    ],
];
