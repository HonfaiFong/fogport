<?php

declare(strict_types=1);

namespace app\Modules\Can\Facade;

/** Can 对 Chat 提供的受控接口：从罐头 / 评论反查可私聊的底层目标与作者单帖身份。 */
interface CanChatFacadeInterface
{
    /**
     * 发起私聊前的目标预解析（无锁读）：复用可见性唯一实现——
     * 罐头按详情口径、评论要求 NORMAL 且父罐可见；目标作者被拉黑视为不可见。
     * 不可解析（不存在 / 不可见 / 评论折叠删除）返回 null，调用方统一按 404 兜底。
     */
    public function resolveChatTarget(string $sourceType, string $sourceId, string $actorUserId): ?CanChatTarget;

    /**
     * 会话创建事务内、拿用户对锁后的来源复核（持锁读）：
     * CAN 复用父罐持锁读；COMMENT 锁父罐后复核评论 NORMAL 与作者关系不变。
     * 复核失败（来源已删除 / 隐藏 / 折叠）返回 null，调用方回滚并按 404 兜底。
     */
    public function lockChatTarget(string $sourceType, string $sourceId, string $actorUserId): ?CanChatTarget;
}
