<?php

declare(strict_types=1);

namespace app\Modules\Identity\Presenter;

use app\Modules\Identity\Model\Persona;

/** 仅用于本人管理分身。公开展示使用 AuthorPresenter。 */
final class PersonaPresenter
{
    public static function render(Persona $persona): array
    {
        return [
            'id' => $persona->id,
            'alias_name' => $persona->alias_name,
            'avatar_code' => $persona->avatar_code,
            'mood_tag' => $persona->mood_tag,
            'is_ephemeral' => $persona->is_ephemeral,
            'created_at' => $persona->created_at->utc()->toIso8601String(),
        ];
    }
}
