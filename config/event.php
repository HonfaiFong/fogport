<?php

/**
 * 模块间解耦事件监听注册（webman/event）。
 *
 * 规范要求（PROJECT_SPEC.md 3.2）：反向联动统一走进程内事件总线，
 * 避免模块之间直接依赖。载荷只含内部标识（见 00-conventions 提交后事件清单）。
 */
use app\Modules\Can\Listener\ProjectPoolOnContentModerated;
use app\Modules\Notification\Listener\RecordNotificationOnCanInteraction;
use app\Modules\Safety\Listener\CleanupBlocksOnUserDeleted;
use app\support\Realtime\KickListener;

return [
    'chat.message_created' => [\app\Modules\Notification\Service\PushDispatchService::class, 'enqueue'],
    'safety.pair_blocked' => [\app\Modules\Chat\Facade\ChatDeletionFacade::class, 'onBlock'],
    'identity.session_revoked' => [KickListener::class, 'handle'],
    'identity.user_sessions_revoked' => [KickListener::class, 'handle'],
    // Safety 监听注销事件清理双向拉黑（监听器内部经容器现场解析服务，不在属性中缓存）
    'identity.user_deleted' => [CleanupBlocksOnUserDeleted::class, 'handle'],
    // Can 监听众包自动处置提交后维护捞罐池：CAN 暗隐藏移出池，COMMENT 折叠重算父罐投影
    'safety.content_auto_moderated' => [ProjectPoolOnContentModerated::class, 'handle'],
    // Notification 监听 Can 互动提交后事件：事件名严格限定通知类型，幂等落库并触发在线刷新
    'can.commented' => [RecordNotificationOnCanInteraction::class, 'onCommented'],
    'can.replied' => [RecordNotificationOnCanInteraction::class, 'onReplied'],
    'can.liked' => [RecordNotificationOnCanInteraction::class, 'onLiked'],
];
