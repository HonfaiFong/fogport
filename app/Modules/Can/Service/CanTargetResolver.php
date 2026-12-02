<?php

declare(strict_types=1);

namespace app\Modules\Can\Service;

use app\Modules\Safety\Contract\TargetResolverInterface;
use app\Modules\Safety\DTO\ResolvedTarget;
use Closure;

/**
 * Safety 载体 CAN 的穿透解析：载体 ID → 可见性裁决后的底层真实作者。
 *
 * 可见性复用 CanService::resolveVisibleCan()（与罐头详情同一条读路径，规则唯一实现）：
 * DELETED 对所有人不存在；PRIVATE / SHADOW_HIDDEN 仅作者本人可解析；PUBLIC 按双向拉黑过滤。
 * 不可见一律返回 null，Safety 侧统一按「目标不存在」404，不区分原因。
 * display_label 固定为「一条罐头」：脱敏，禁止携带内容或作者信息，防反推。
 *
 * 组合根经闭包惰性取 CanService（装配期不实例化，避免 Safety ↔ Can 构造环）；
 * 本类无状态，进程内单例复用。载体类型按契约用字面量表达，不 import Safety 业务模型。
 */
final readonly class CanTargetResolver implements TargetResolverInterface
{
    /** Safety TargetRegistry 的载体类型（契约字面量，仅 CAN） */
    private const string SOURCE_TYPE = 'CAN';

    /** @param Closure(): CanService $canService 惰性服务提供器 */
    public function __construct(private Closure $canService)
    {
    }

    public function resolve(string $targetId, string $actorUserId): ?ResolvedTarget
    {
        $can = ($this->canService)()->resolveVisibleCan($targetId, $actorUserId);
        if ($can === null) {
            return null;
        }

        return new ResolvedTarget($can->author_user_id, self::SOURCE_TYPE, $can->id, '一条罐头');
    }
}
