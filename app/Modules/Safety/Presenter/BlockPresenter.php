<?php

namespace app\Modules\Safety\Presenter;

use app\Modules\Safety\Model\UserBlock;

/**
 * 拉黑列表的出站白名单：只输出载体类型、脱敏标签与时间。
 *
 * 绝不输出 blocker_user_id / blocked_user_id / source_context 原文或对方昵称——
 * 列表语义是「我屏蔽了哪些载体」，防止从列表反推对方身份。
 */
final class BlockPresenter
{
    public static function render(UserBlock $block): array
    {
        return [
            'id' => $block->id,
            'source_type' => (string) ($block->source_context['source_type'] ?? ''),
            'display_label' => (string) ($block->source_context['display_label'] ?? ''),
            'created_at' => $block->created_at?->utc()->toIso8601String(),
        ];
    }
}
