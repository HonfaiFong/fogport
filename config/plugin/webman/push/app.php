<?php

return [
    'enable' => filter_var(env('WS_ENABLED', true), FILTER_VALIDATE_BOOL),
    'websocket' => env('WS_LISTEN', 'websocket://0.0.0.0:8788'),
    'api' => env('PUSH_API_LISTEN', 'http://127.0.0.1:3232'),
    'app_key' => (string) env('PUSH_APP_KEY', ''),
    'app_secret' => (string) env('PUSH_APP_SECRET', ''),
    'auth' => '/v1/push/auth',
    'channel_hook' => '',
];
