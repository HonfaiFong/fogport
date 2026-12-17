<?php

declare(strict_types=1);

namespace app\Modules\Chat\Enum;

/**
 * 会话偏好字段（PATCH /conversations/{id}/preferences）：每次请求仅允许设置一个字段，
 * 严格布尔值。置顶与归档互斥（归档自动取消置顶，置顶自动解除归档，取消归档不恢复置顶）。
 */
enum ConversationPreferenceField: string
{
    case Pinned = 'pinned';

    case Archived = 'archived';
}
