<?php

/**
 * 进程级容器（Illuminate\Container\Container，与 app/bootstrap/Database.php 的 Facade 根容器同一实例）。
 *
 * 装配铁律（PROJECT_SPEC.md 3.3「常驻内存容器」）：
 * - singleton：仅限无状态、只依赖 config 的服务，进程生命周期内复用一次；
 * - bind：请求级绑定，每次解析都构建新实例——凡涉及按请求获取连接（TicketStore 延迟到
 *   issue/consume 现场取 Redis 连接）或请求态的服务必须走 bind，严禁常驻内存缓存连接与用户态。
 * 控制器在 app.controller_reuse=false 下每请求经 make() 重建，构造函数依赖由本容器自动装配。
 *
 * 装配分工：构造函数全类依赖的服务直接 `singleton(类名)` 交给自动装配；
 * 只有标量 / config / 需要惰性组合的依赖才写显式闭包（TargetRegistry 的载体映射
 * 保留惰性闭包，避免 Safety ↔ Can 构造环）。
 */

use app\Modules\Can\Facade\CanChatFacade;
use app\Modules\Can\Facade\CanChatFacadeInterface;
use app\Modules\Can\Facade\CanNotificationFacade;
use app\Modules\Can\Facade\CanNotificationFacadeInterface;
use app\Modules\Can\Service\CanModerationHandler;
use app\Modules\Can\Service\CanPool;
use app\Modules\Can\Service\CanService;
use app\Modules\Can\Service\CanTargetResolver;
use app\Modules\Can\Service\CommentModerationHandler;
use app\Modules\Can\Service\CommentService;
use app\Modules\Can\Service\CommentTargetResolver;
use app\Modules\Can\Service\DiscoveryService;
use app\Modules\Can\Service\LikeService;
use app\Modules\Can\Service\MyContentService;
use app\Modules\Chat\Service\ChatRealtimeService;
use app\Modules\Chat\Service\ConversationService;
use app\Modules\Chat\Service\ConversationTargetResolver;
use app\Modules\Chat\Service\MessageService;
use app\Modules\Notification\Service\NotificationRealtimeService;
use app\Modules\Notification\Service\NotificationService;
use app\Modules\Identity\Contract\UserBlockCheckerInterface;
use app\Modules\Identity\Facade\IdentityFacade;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use app\Modules\Identity\Service\AccountService;
use app\Modules\Identity\Service\AuthService;
use app\Modules\Identity\Service\BannedIdentityService;
use app\Modules\Identity\Service\PersonaService;
use app\Modules\Identity\Service\PushDeviceService;
use app\Modules\Identity\Service\TicketStore;
use app\Modules\Identity\Service\TokenService;
use app\Modules\Identity\Social\SocialVerifier;
use app\Modules\Safety\Contract\ModerationProviderInterface;
use app\Modules\Safety\Facade\SafetyFacade;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use app\Modules\Safety\Facade\UserBlockChecker;
use app\Modules\Safety\Service\BlockService;
use app\Modules\Safety\Service\DeviceFingerprintService;
use app\Modules\Safety\Service\ModerationService;
use app\Modules\Safety\Service\NullModerationProvider;
use app\Modules\Safety\Service\ReportService;
use app\Modules\Safety\Service\SensitiveWordFilter;
use app\Modules\Safety\Service\TargetRegistry;
use app\support\Realtime\RealtimePusher;
use Illuminate\Container\Container;
use Illuminate\Redis\Connections\Connection;
use support\Redis;

$container = Container::getInstance();

// ---- 无状态单例：构建一次，进程内复用 ----
// 标量 / config / fromConfig 依赖：显式闭包
$container->singleton(SocialVerifier::class, static fn (): SocialVerifier => SocialVerifier::fromConfig(config('identity.social')));
$container->singleton(TokenService::class, static fn (): TokenService => TokenService::fromConfig(config('identity.jwt')));
$container->singleton(BannedIdentityService::class, static fn (): BannedIdentityService => new BannedIdentityService(config('identity.ban_marker_secret')));
$container->singleton(PersonaService::class, static fn (): PersonaService => new PersonaService((int) config('identity.persona_max_count')));
$container->singleton(SensitiveWordFilter::class, static fn (): SensitiveWordFilter => SensitiveWordFilter::fromConfig(config('safety.sensitive_words')));
$container->singleton(DeviceFingerprintService::class, static fn (): DeviceFingerprintService => new DeviceFingerprintService((string) config('safety.fingerprint_secret')));

// 接口 → 实现的单例桥接：全类依赖，自动装配
$container->singleton(IdentityFacadeInterface::class, IdentityFacade::class);
$container->singleton(ModerationProviderInterface::class, NullModerationProvider::class);
// Safety 实现 Identity 的拉黑判定契约（Identity 不反向依赖 Safety）
$container->singleton(UserBlockCheckerInterface::class, UserBlockChecker::class);
$container->singleton(SafetyFacadeInterface::class, SafetyFacade::class);

// 全类依赖的无状态服务：只登记生命周期（不写闭包），依赖由容器按构造签名自动装配
$container->singleton(PushDeviceService::class);
$container->singleton(RealtimePusher::class);
$container->singleton(BlockService::class);
$container->singleton(ModerationService::class);
$container->singleton(LikeService::class);
$container->singleton(MyContentService::class);
// CommentModerationHandler 只由 TargetRegistry 固定映射构造（生产无其它消费者），
// 不重复注册单例——保留一个装配点

// Safety 注册表：载体映射在装配期固定（CAN / COMMENT 由 Can 模块提供真实解析与处置，
// 闭包惰性解析服务，装配期不实例化，避免 Safety ↔ Can 构造环；CONVERSATION 由 Chat
// 提供解析，只落库待人工复核、无自动处置器）。未注册的载体仍按「目标不存在」404。
$container->singleton(TargetRegistry::class, static fn (): TargetRegistry => new TargetRegistry(
    [
        'CAN' => new CanTargetResolver(
            static fn (): CanService => $container->get(CanService::class),
        ),
        'COMMENT' => new CommentTargetResolver(
            static fn (): CanService => $container->get(CanService::class),
            static fn (): SafetyFacadeInterface => $container->get(SafetyFacadeInterface::class),
        ),
        'CONVERSATION' => new ConversationTargetResolver(),
    ],
    [
        'CAN' => new CanModerationHandler(),
        'COMMENT' => new CommentModerationHandler(),
    ],
));

// ReportService 带标量阈值依赖：显式闭包
$container->singleton(ReportService::class, static function (Container $container): ReportService {
    return new ReportService(
        $container[TargetRegistry::class],
        $container[IdentityFacadeInterface::class],
        (int) config('safety.auto_moderation_threshold'),
    );
});

// Can 无状态服务：罐头读写、评论、共鸣、捞罐池（依赖 Identity / Safety 门面单例与密钥配置）
$container->singleton(CanPool::class, static function (Container $container): CanPool {
    $pool = (array) config('can.pool');
    return new CanPool(
        $container[IdentityFacadeInterface::class],
        $container[SafetyFacadeInterface::class],
        (int) ($pool['candidate_batch'] ?? 200),
        (int) ($pool['candidate_batches'] ?? 3),
        (int) ($pool['seen_ttl_seconds'] ?? 604800),
        (int) ($pool['keep_top'] ?? 5000),
        (int) ($pool['restore_window_minutes'] ?? 120),
    );
});
$container->singleton(CanService::class, static function (Container $container): CanService {
    return new CanService(
        $container[IdentityFacadeInterface::class],
        $container[SafetyFacadeInterface::class],
        $container[CanPool::class],
        (string) config('identity.scoped_token_secret'),
    );
});
$container->singleton(CommentService::class, static function (Container $container): CommentService {
    return new CommentService(
        $container[IdentityFacadeInterface::class],
        $container[SafetyFacadeInterface::class],
        $container[CanService::class],
        $container[CanPool::class],
        (string) config('identity.scoped_token_secret'),
    );
});
// 跨海发现流（M8）：白名单是运营配置的产品决策值，注入原始 config 值（config/can.php，不走 .env）；
// 严格校验与去重统一收敛在 DiscoveryService 构造函数（parseAllowedSeaIds 唯一入口），装配层不做二次解析
$container->singleton(DiscoveryService::class, static function (Container $container): DiscoveryService {
    return new DiscoveryService(
        $container[IdentityFacadeInterface::class],
        $container[SafetyFacadeInterface::class],
        config('can.discovery.allowed_sea_ids'),
    );
});

// Chat：CanChatFacade（复用 Can 可见性唯一实现）走接口桥接；会话 / 实时服务全类依赖自动装配；
// 消息服务带撤回窗口 / 撤回写开关标量依赖：闭包注入并经构造期严格校验（非法配置启动期即失败）
$container->singleton(CanChatFacadeInterface::class, CanChatFacade::class);
$container->singleton(ConversationService::class);
$container->singleton(ChatRealtimeService::class);
$container->singleton(MessageService::class, static function (Container $container): MessageService {
    // 撤回窗口 / 写开关原始 config 值直接进构造，严格校验收敛在 MessageService 构造唯一入口
    return new MessageService(
        $container[IdentityFacadeInterface::class],
        $container[SafetyFacadeInterface::class],
        $container[ConversationService::class],
        $container[ChatRealtimeService::class],
        config('chat.recall_window_seconds'),
        config('chat.recall_enabled'),
    );
});

// Notification：CanNotificationFacade（只读批量可见性裁决）走接口桥接；通知 / 实时服务全类依赖自动装配
$container->singleton(CanNotificationFacadeInterface::class, CanNotificationFacade::class);
$container->singleton(NotificationService::class);
$container->singleton(NotificationRealtimeService::class);

// ---- 请求级绑定：每次解析现取现用，不跨请求持有连接 ----
// 向 TicketStore 传入延迟 provider：只在 issue()/consume() 时从池取当前可用连接，不在构造期或实例上缓存连接。
$container->bind(
    TicketStore::class,
    static fn (): TicketStore => new TicketStore(static fn (): Connection => Redis::connection(), (int) config('identity.ticket_ttl')),
);
$container->bind(AuthService::class, static function (Container $container): AuthService {
    return new AuthService(
        config('identity'),
        $container[TokenService::class],
        $container[TicketStore::class],
        $container[SocialVerifier::class],
        $container[BannedIdentityService::class],
    );
});
$container->bind(AccountService::class, static function (Container $container): AccountService {
    return new AccountService(
        $container[TokenService::class],
        $container[TicketStore::class],
        $container[SocialVerifier::class],
        $container[BannedIdentityService::class],
        $container[UserBlockCheckerInterface::class],
    );
});

return $container;
