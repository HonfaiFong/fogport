<?php

declare(strict_types=1);

namespace app\Modules\Can\Presenter;

use app\Modules\Can\Model\Can;
use app\Modules\Can\Model\CanParticipant;
use LogicException;

/**
 * Can / Comment 共享的作者规格构建（内部 spec，交 IdentityFacade::renderAuthorsBatch 批量渲染）。
 *
 * 两处出站的唯一差异：
 * - REAL 的守护展示：罐头楼主携带罐级 show_guardian 开关；真身评论固定关闭；
 * - PERSONA 的楼主位：罐头作者恒 is_op=true；评论作者按 participant 是否罐主推导。
 *
 * 其余完全一致：REAL 用 participant.user_id，PERSONA 携带单帖 scoped_token；
 * 身份模式非法一律 fail closed 抛 LogicException（绝不降级为 REAL 渲染）。
 */
final class ParticipantAuthorSpec
{
    /** 罐头楼主 spec：REAL 携带罐级 show_guardian，PERSONA 恒为楼主位 */
    public static function forCanOwner(Can $can, CanParticipant $op): array
    {
        return self::build(
            "罐头 $can->id 的楼主",
            $op,
            realShowGuardian: (bool) $can->show_guardian,
            personaIsOp: true,
        );
    }

    /** 评论作者 spec：REAL 守护展示固定关闭，PERSONA 按是否罐主推导 is_op */
    public static function forCommentAuthor(Can $can, CanParticipant $participant): array
    {
        return self::forCommentAuthorByOwner($can->author_user_id, $participant);
    }

    /** 评论作者 spec（跨罐批量渲染直接传入父罐作者 ID，免额外加载整行 Can） */
    public static function forCommentAuthorByOwner(string $canAuthorUserId, CanParticipant $participant): array
    {
        return self::build(
            '评论作者',
            $participant,
            realShowGuardian: false,
            personaIsOp: $participant->user_id === $canAuthorUserId,
        );
    }

    private static function build(
        string $context,
        CanParticipant $participant,
        bool $realShowGuardian,
        bool $personaIsOp,
    ): array {
        return match ($participant->identity_mode) {
            CanParticipant::MODE_REAL => [
                'mode' => 'REAL',
                'user_id' => $participant->user_id,
                'show_guardian' => $realShowGuardian,
            ],
            CanParticipant::MODE_PERSONA => [
                'mode' => 'PERSONA',
                'persona_id' => (string) $participant->persona_id,
                'scoped_token' => $participant->scoped_token,
                'is_op' => $personaIsOp,
            ],
            // @noinspection PhpUnhandledExceptionInspection 数据库 CHECK 已限定身份模式，这里防御历史脏数据
            default => throw new LogicException("$context 身份模式非法：$participant->identity_mode"),
        };
    }
}
