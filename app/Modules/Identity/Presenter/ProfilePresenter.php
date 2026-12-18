<?php

namespace app\Modules\Identity\Presenter;

use app\Modules\Identity\Model\User;

/**
 * 真身资料的出站白名单，GET / PATCH /me 与登录、注册响应共用。
 *
 * 头像链路开放前，客户端根据 avatar_url=null 显示默认头像。
 */
final class ProfilePresenter
{
    public static function render(User $user): array
    {
        return [
            'id' => $user->id,
            'nickname' => $user->nickname,
            'avatar_url' => $user?->avatar_media_id ? "/v1/users/{$user->id}/avatar/{$user->avatar_media_id}" : null,
            'bio' => $user->bio,
            'gender' => $user->gender,
            'created_at' => $user->created_at?->utc()->toIso8601String(),
        ];
    }
}
