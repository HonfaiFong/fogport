<?php

/**
 * 进程级容器（Illuminate\Container\Container，与 app/bootstrap/Database.php 的 Facade 根容器同一实例）。
 *
 * 装配铁律（PROJECT_SPEC.md 3.3「常驻内存容器」）：
 * - singleton：仅限无状态、只依赖 config 的服务，进程生命周期内复用一次；
 * - bind：请求级绑定，每次解析都构建新实例——凡持有连接（TicketStore 的 Redis 连接按请求从池中取）
 *   或请求态的服务必须走 bind，严禁常驻内存缓存连接与用户态。
 * 控制器在 app.controller_reuse=false 下每请求经 make() 重建，构造函数依赖由本容器自动装配。
 */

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
use app\Modules\Safety\Service\BlockCache;
use app\Modules\Safety\Service\BlockService;
use app\Modules\Safety\Service\DeviceFingerprintService;
use app\Modules\Safety\Service\ModerationService;
use app\Modules\Safety\Service\NullModerationProvider;
use app\Modules\Safety\Service\ReportService;
use app\Modules\Safety\Service\SensitiveWordFilter;
use app\Modules\Safety\Service\TargetRegistry;
use app\support\Realtime\RealtimePusher;
use Illuminate\Container\Container;
use support\Redis;

$container = Container::getInstance();

// ---- 无状态单例：构建一次，进程内复用 ----
$container->singleton(SocialVerifier::class, static fn (): SocialVerifier => SocialVerifier::fromConfig(config('identity.social')));
$container->singleton(TokenService::class, static fn (): TokenService => TokenService::fromConfig(config('identity.jwt')));
$container->singleton(BannedIdentityService::class, static fn (): BannedIdentityService => new BannedIdentityService(config('identity.ban_marker_secret')));
$container->singleton(PersonaService::class, static fn (): PersonaService => new PersonaService((int) config('identity.persona_max_count')));
$container->singleton(PushDeviceService::class);
$container->singleton(RealtimePusher::class);
$container->singleton(IdentityFacadeInterface::class, IdentityFacade::class);
// Safety 无状态只读服务：注册表、敏感词 DFA、设备指纹（只持密钥）、机审委托与异步机审服务（不持连接）
$container->singleton(TargetRegistry::class);
$container->singleton(SensitiveWordFilter::class, static fn (): SensitiveWordFilter => SensitiveWordFilter::fromConfig(config('safety.sensitive_words')));
$container->singleton(DeviceFingerprintService::class, static fn (): DeviceFingerprintService => new DeviceFingerprintService((string) config('safety.fingerprint_secret')));
$container->singleton(ModerationProviderInterface::class, NullModerationProvider::class);
$container->singleton(ModerationService::class);

// ---- 请求级绑定：每次解析现取现用，不跨请求持有连接 ----
// Redis::connection() 每次解析时从连接池获取当前请求可用的连接，严禁在单例里缓存返回值。
$container->bind(TicketStore::class, static fn (): TicketStore => new TicketStore(Redis::connection(), (int) config('identity.ticket_ttl')));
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
// Safety：凡持有 Redis 连接或依赖它的一律 bind（BlockCache / BlockService / ReportService / Facade / UserBlockChecker）
$container->bind(BlockCache::class, static fn (): BlockCache => new BlockCache(Redis::connection(), (int) config('safety.block_cache_ttl')));
$container->bind(BlockService::class, static function (Container $container): BlockService {
    return new BlockService($container[TargetRegistry::class], $container[BlockCache::class]);
});
$container->bind(ReportService::class, static function (Container $container): ReportService {
    return new ReportService(
        $container[TargetRegistry::class],
        $container[IdentityFacadeInterface::class],
        (int) config('safety.auto_moderation_threshold'),
    );
});
$container->bind(SafetyFacadeInterface::class, static function (Container $container): SafetyFacade {
    return new SafetyFacade(
        $container[BlockService::class],
        $container[SensitiveWordFilter::class],
        $container[DeviceFingerprintService::class],
    );
});
$container->bind(UserBlockCheckerInterface::class, static function (Container $container): UserBlockChecker {
    return new UserBlockChecker($container[BlockService::class]);
});

return $container;
