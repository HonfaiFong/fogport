<?php

declare(strict_types=1);

return [
    'enabled' => filter_var(env('OFFLINE_PUSH_ENABLED', false), FILTER_VALIDATE_BOOL),
    'endpoint' => env('OFFLINE_PUSH_ENDPOINT', ''),
    'token' => env('OFFLINE_PUSH_TOKEN', ''),
];
