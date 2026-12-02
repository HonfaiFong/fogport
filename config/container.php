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
    );
});

return $container;
