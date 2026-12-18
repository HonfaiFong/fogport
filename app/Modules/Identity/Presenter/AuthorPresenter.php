<?php

declare(strict_types=1);

namespace app\Modules\Identity\Presenter;

use app\Modules\Identity\Model\Persona;
use app\Modules\Identity\Model\User;

/** 公开作者与会话对端的出站白名单。 */
final class AuthorPresenter
{
    public static function renderReal(?User $user, bool $showGuardian = false): array
    {
        return self::realFields($user) + ['is_guardian' => $showGuardian && $user?->is_guardian];
    }

    public static function renderPersona(?Persona $persona, string $scopedToken, bool $isOp = false): array
    {
        return ['mode' => 'PERSONA', 'scoped_token' => $scopedToken]
            + self::personaFields($persona)
            + ['is_op' => $isOp];
    }

    public static function renderConversationPeer(bool $revealed, ?User $realUser, ?Persona $persona): array
    {
        if ($revealed) {
            return self::realFields($realUser);
        }

        return ['mode' => 'PERSONA'] + self::personaFields($persona);
    }

    private static function realFields(?User $user): array
    {
        return [
            'mode' => 'REAL',
            'user_id' => $user?->id,
            'display_name' => $user?->nickname ?? '已注销用户',
            'avatar_url' => $user?->avatar_media_id ? "/v1/users/{$user->id}/avatar/{$user->avatar_media_id}" : null,
        ];
    }

    private static function personaFields(?Persona $persona): array
    {
        return [
            'display_name' => $persona?->alias_name ?? '已注销用户',
            'avatar_code' => $persona?->avatar_code,
            'mood_tag' => $persona?->mood_tag,
        ];
    }
}
