<?php

declare(strict_types=1);

namespace app\Modules\Can\Presenter;

use app\Modules\Can\Model\Can;
use app\Modules\Can\Model\CanLike;
use app\Modules\Can\Model\CanParticipant;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use Illuminate\Support\Collection;
use LogicException;


/**
 * 罐头出站白名单：id / sea_id / content / visibility / allow_comment /
 * reply_count / like_count / created_at / author（经 Identity renderAuthorsBatch 批量白名单渲染）/
 * liked_by_me（当前读者是否已共鸣，一次批量读）。
 *
 * 隐私红线：PERSONA 视图绝不携带真实 author_user_id（renderPersona 六字段白名单）；
 * SHADOW_HIDDEN 对出站一律映射为 PUBLIC，不向任何人（含作者）泄露众包暗隐藏状态。
 * 作者身份 fail closed：楼主 participant 缺失或身份模式非法时直接抛异常（500），
 * 绝不降级为 REAL 渲染——降级会把真实作者 UUID / 昵称错误泄露给匿名分身位。
 */
final class CanPresenter
{
    /**
     * 批量渲染一页罐头视图（与输入同序同键）。
     *
     * 身份一次批量参加者读（楼主按 (can_id, author_user_id) 组合键匹配）
     * + 一次 Identity renderAuthorsBatch：真身项携带 show_guardian，
     * 分身项携带单帖 scoped_token；共鸣状态一次批量读。
     *
     * @param iterable<Can> $cans
     * @return list<array>
     */
    public static function renderMany(iterable $cans, IdentityFacadeInterface $identity, string $viewerId): array
    {
        $cans = $cans instanceof Collection ? $cans->all() : (is_array($cans) ? $cans : iterator_to_array($cans));
        if ($cans === []) {
            return [];
        }

        // 一次批量读楼主身份（组合键 can_id + user_id === author_user_id）
        $participants = CanParticipant::query()
            ->whereIn('can_id', array_map(static fn (Can $can): string => $can->id, $cans))
            ->whereIn('user_id', array_map(static fn (Can $can): string => $can->author_user_id, $cans))
            ->get()
            ->keyBy(static fn (CanParticipant $participant): string => $participant->can_id . ':' . $participant->user_id);

        // 一次批量读当前读者的共鸣状态
        $liked = CanLike::query()
            ->whereIn('can_id', array_map(static fn (Can $can): string => $can->id, $cans))
            ->where('user_id', $viewerId)
            ->pluck('can_id')
            ->flip();

        $specs = [];
        foreach ($cans as $can) {
            $op = $participants[$can->id . ':' . $can->author_user_id]
                ?? throw new LogicException("罐头 $can->id 缺失楼主身份记录（can_participants）");
            $specs[$can->id] = self::authorSpec($can, $op);
        }

        $authors = $identity->renderAuthorsBatch($specs);

        $views = [];
        foreach ($cans as $can) {
            $views[] = [
                'id' => $can->id,
                'sea_id' => $can->sea_id,
                'content' => $can->content,
                'visibility' => $can->visibility === Can::VISIBILITY_SHADOW_HIDDEN ? Can::VISIBILITY_PUBLIC : $can->visibility,
                'allow_comment' => $can->allow_comment,
                'reply_count' => $can->reply_count,
                'like_count' => $can->like_count,
                'created_at' => $can->created_at?->utc()->toIso8601String(),
                'author' => $authors[$can->id],
                'liked_by_me' => $liked->has($can->id),
            ];
        }

        return $views;
    }

    /** @return array{mode: string, user_id?: string, show_guardian?: bool, persona_id?: string, scoped_token?: string} */
    private static function authorSpec(Can $can, CanParticipant $op): array
    {
        return match ($op->identity_mode) {
            CanParticipant::MODE_REAL => ['mode' => 'REAL', 'user_id' => $can->author_user_id, 'show_guardian' => $can->show_guardian],
            CanParticipant::MODE_PERSONA => [
                'mode' => 'PERSONA',
                'persona_id' => (string) $op->persona_id,
                'scoped_token' => $op->scoped_token,
                'is_op' => true,
            ],
            default => throw new LogicException("罐头 $can->id 的楼主身份模式非法：$op->identity_mode"),
        };
    }
}
