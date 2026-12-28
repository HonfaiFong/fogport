<?php

declare(strict_types=1);

return [
    'CAN_IMAGE' => filter_var(env('MEDIA_CAN_IMAGE_ENABLED', false), FILTER_VALIDATE_BOOL),
    'CHAT_IMAGE' => filter_var(env('MEDIA_CHAT_IMAGE_ENABLED', false), FILTER_VALIDATE_BOOL),
    'CHAT_VOICE' => filter_var(env('MEDIA_CHAT_VOICE_ENABLED', false), FILTER_VALIDATE_BOOL),
    'AVATAR' => filter_var(env('MEDIA_AVATAR_ENABLED', false), FILTER_VALIDATE_BOOL),
];
