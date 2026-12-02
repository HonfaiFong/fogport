<?php

declare(strict_types=1);

namespace app\Modules\Can\Service;

use app\Modules\Can\Model\Comment;
use app\Modules\Safety\Contract\TargetResolverInterface;
use app\Modules\Safety\DTO\ResolvedTarget;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use Closure;
use Ramsey\Uuid\Uuid;

/**
 * Safety 载体 COMMENT 的穿透解析：评论 ID → 可见性裁决后的底层真实作者。
 *
 * 可见性与评论列表同口径：父罐经 CanService::resolveVisibleCan（唯一实现）裁决；
 * 评论必须 NORMAL（折叠 / 已删除不可解析）；评论作者被拉黑则不可见。
 * 不可见一律返回 null，Safety 侧统一按「目标不存在」404。
 * display_label 固定为「一条评论」：脱敏，禁止携带内容或作者信息，防反推。
 *
 * 组合根经闭包惰性取 CanService / SafetyFacade（装配期不实例化，避免 Safety ↔ Can 构造环）；
 * 本类无状态，进程内单例复用。载体类型按契约用字面量表达，不 import Safety 业务模型。
 */
final readonly class CommentTargetResolver implements TargetResolverInterface
{
    /** Safety TargetRegistry 的载体类型（契约字面量，仅 COMMENT） */
    private const string SOURCE_TYPE = 'COMMENT';

    /**
     * @param Closure(): CanService $canService 惰性服务提供器
     * @param Closure(): SafetyFacadeInterface $safety 惰性门面提供器
     */
    public function __construct(
        private Closure $canService,
        private Closure $safety,
    ) {
    }

    public function resolve(string $targetId, string $actorUserId): ?ResolvedTarget
    {
        $commentId = strtolower($targetId);
        if (strlen($commentId) !== 36 || !Uuid::isValid($commentId)) {
            return null;
        }
        $comment = Comment::query()->whereKey($commentId)->first();
        if ($comment === null || $comment->status !== Comment::STATUS_NORMAL) {
            return null;
        }
        // 父罐不可见（含拉黑作者）则评论不可解析
        $can = ($this->canService)()->resolveVisibleCan($comment->can_id, $actorUserId);
        if ($can === null) {
            return null;
        }
        if ($comment->author_user_id !== $actorUserId
            && ($this->safety)()->isMutuallyBlocked($actorUserId, $comment->author_user_id)) {
            return null;
        }

        return new ResolvedTarget($comment->author_user_id, self::SOURCE_TYPE, $comment->id, '一条评论');
    }
}
