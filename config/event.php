<?php

/**
 * 模块间解耦事件监听注册（webman/event）。
 *
 * 规范要求（PROJECT_SPEC.md 3.2）：反向联动统一走进程内事件总线，
 * 例如 Safety 拉黑后触发 safety.user_blocked，由 Chat 监听并关闭会话，
 * 避免模块之间直接依赖。
 */
use app\Modules\Can\Listener\ProjectPoolOnContentModerated;
use app\Modules\Chat\Listener\SyncConversationStatusOnBlockRelation;
use app\Modules\Safety\Listener\CleanupBlocksOnUserDeleted;
use app\support\Realtime\KickListener;

return [
    'identity.session_revoked' => [KickListener::class, 'handle'],
    'identity.user_sessions_revoked' => [KickListener::class, 'handle'],
    // Safety 监听注销事件清理双向拉黑（监听器内部经容器现场解析服务，不在属性中缓存）
    'identity.user_deleted' => [CleanupBlocksOnUserDeleted::class, 'handle'],
    // Can 监听众包自动处置提交后维护捞罐池：CAN 暗隐藏移出池，COMMENT 折叠重算父罐投影
    'safety.content_auto_moderated' => [ProjectPoolOnContentModerated::class, 'handle'],
    // Chat 监听拉黑联动：两个事件进入同一处理器，用户对锁内据当前真值收敛会话状态
    //（任一方向拉黑封闭、最后方向解除恢复，事件乱序 / 陈旧重放最终一致）
    'safety.user_blocked' => [SyncConversationStatusOnBlockRelation::class, 'handle'],
    'safety.user_unblocked' => [SyncConversationStatusOnBlockRelation::class, 'handle'],
];