<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Modules\Chat\Controller\PushAuthController;
use app\Modules\Identity\Contract\UserBlockCheckerInterface;
use app\Modules\Identity\Controller\AuthController;
use app\Modules\Identity\Controller\DeviceController;
use app\Modules\Identity\Controller\MeController;
use app\Modules\Identity\Controller\PersonaController;
use app\Modules\Identity\Controller\UserController;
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
use app\Modules\Safety\Controller\BlockController;
use app\Modules\Safety\Controller\ReportController;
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
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionException;
use ReflectionNamedType;
use ReflectionProperty;
use tests\Support\HttpKernel;
use tests\Support\StubBlockChecker;
use Webman\Config;

/**
 * 组合根装配契约（PROJECT_SPEC.md 3.3「常驻内存容器」铁律）。
 *
 * - 无状态服务 singleton：进程内 get() 复用同一实例；
 * - 请求级服务 bind：isShared=false，每次解析构建新实例（TicketStore / BlockCache 按请求取 Redis 连接）；
 * - 控制器在 controller_reuse=false 下每请求经 make() 重建，构造函数依赖由容器自动装配。
 *
 * 不触碰真实 Redis / PostgreSQL：涉及 Redis 连接的解析（TicketStore / BlockCache）用反射构造的
 * 无状态实例替换，涉及 Identity 契约的 UserBlockCheckerInterface 用恒 false 桩替换；
 * tearDown 恢复 config/container.php 的原始绑定，不影响同进程内的其他测试。
 */
final class ContainerTest extends TestCase
{
    /** @var list<string> config/container.php 中声明的无状态单例 */
    private const array SINGLETONS = [
        SocialVerifier::class,
        TokenService::class,
        BannedIdentityService::class,
        PersonaService::class,
        PushDeviceService::class,
        RealtimePusher::class,
        IdentityFacadeInterface::class,
        TargetRegistry::class,
        SensitiveWordFilter::class,
        DeviceFingerprintService::class,
        ModerationProviderInterface::class,
        ModerationService::class,
    ];

    /** @var list<string> config/container.php 中声明的请求级绑定 */
    private const array REQUEST_SCOPED = [
        TicketStore::class,
        AuthService::class,
        AccountService::class,
        BlockCache::class,
        BlockService::class,
        ReportService::class,
        SafetyFacadeInterface::class,
        UserBlockCheckerInterface::class,
    ];

    private Container $container;

    public static function setUpBeforeClass(): void
    {
        // 单例闭包按 config 惰性构建：补齐本地 .env 缺省时缺失的密钥，且与 tests/Support/HttpKernel
        // 的运行时密钥保持一致——同进程整包运行时，Feature 内核重载配置会经 config/container.php
        // 重新注册绑定并丢弃旧实例（dropStaleInstances），一致的环境让两个套件共享同一语义。
        self::putenv('JWT_ACCESS_SECRET', HttpKernel::JWT_SECRET);
        self::putenv('IDENTITY_BAN_MARKER_SECRET', HttpKernel::BAN_MARKER_SECRET);
        self::putenv('SAFETY_FINGERPRINT_SECRET', HttpKernel::FINGERPRINT_SECRET);
        Config::clear();
        Config::load(config_path(), ['route']);
    }

    protected function setUp(): void
    {
        $this->container = require config_path('container.php');
    }

    protected function tearDown(): void
    {
        // 恢复可能被测试覆盖的绑定，保证同进程后续测试拿到生产装配
        require config_path('container.php');
    }

    public function testContainerIsTheSharedIlluminateInstance(): void
    {
        self::assertSame(Container::getInstance(), $this->container, '必须与 Database 引导的 Facade 根容器同一实例');
        self::assertSame($this->container, \support\Container::instance(), 'support\Container 代理必须指向同一容器');
    }

    public function testStatelessServicesAreRegisteredAsSingletons(): void
    {
        foreach (self::SINGLETONS as $abstract) {
            self::assertTrue($this->container->isShared($abstract), "$abstract 必须是 singleton");
        }

        foreach (self::REQUEST_SCOPED as $abstract) {
            self::assertFalse($this->container->isShared($abstract), "$abstract 必须是请求级 bind");
        }
    }

    public function testSingletonResolutionReusesTheSameInstance(): void
    {
        foreach ([PersonaService::class, PushDeviceService::class, RealtimePusher::class, BannedIdentityService::class, TargetRegistry::class, SensitiveWordFilter::class, DeviceFingerprintService::class, ModerationService::class] as $abstract) {
            self::assertSame($this->container->get($abstract), $this->container->get($abstract), "$abstract 必须复用同一实例");
        }

        $tokens = $this->container->get(TokenService::class);
        self::assertSame($tokens, $this->container->get(TokenService::class));

        $verifier = $this->container->get(SocialVerifier::class);
        self::assertSame($verifier, $this->container->get(SocialVerifier::class));

        $provider = $this->container->get(ModerationProviderInterface::class);
        self::assertInstanceOf(NullModerationProvider::class, $provider, '三方机审未接入前绑定占位 Provider');
        self::assertSame($provider, $this->container->get(ModerationProviderInterface::class));
    }

    public function testFacadeInterfaceResolvesIdentityFacadeWithContainerWiredDependencies(): void
    {
        $facade = $this->container->get(IdentityFacadeInterface::class);
        self::assertInstanceOf(IdentityFacade::class, $facade);
        self::assertSame($facade, $this->container->get(IdentityFacadeInterface::class), '接口绑定同样是单例');

        // 组合根注入的就是容器里的那批单例
        foreach (['personas' => PersonaService::class, 'devices' => PushDeviceService::class, 'tokens' => TokenService::class, 'bannedIdentities' => BannedIdentityService::class] as $property => $abstract) {
            self::assertSame($this->container->get($abstract), self::property($facade, $property), "IdentityFacade.$property 必须来自容器");
        }
    }

    public function testRequestScopedBindingsBuildFreshInstancesPerResolution(): void
    {
        // TicketStore / BlockCache 构造需要 Redis 连接；单测环境用反射构造的占位实例验证装配路径
        $stubStore = (new ReflectionClass(TicketStore::class))->newInstanceWithoutConstructor();
        $this->container->bind(TicketStore::class, static fn (): TicketStore => $stubStore);
        $stubCache = (new ReflectionClass(BlockCache::class))->newInstanceWithoutConstructor();
        $this->container->bind(BlockCache::class, static fn (): BlockCache => $stubCache);

        $first = $this->container->get(AuthService::class);
        $second = $this->container->get(AuthService::class);
        self::assertNotSame($first, $second, 'AuthService 每次解析必须是新实例');
        self::assertSame($stubStore, self::property($first, 'tickets'));
        self::assertSame($stubStore, self::property($second, 'tickets'));

        $accountFirst = $this->container->get(AccountService::class);
        $accountSecond = $this->container->get(AccountService::class);
        self::assertNotSame($accountFirst, $accountSecond, 'AccountService 每次解析必须是新实例');

        // 请求级服务内注入的无状态依赖仍是同一批单例
        self::assertSame($this->container->get(TokenService::class), self::property($first, 'tokens'));
        self::assertSame($this->container->get(SocialVerifier::class), self::property($first, 'social'));
        self::assertSame($this->container->get(BannedIdentityService::class), self::property($first, 'bannedIdentities'));

        // Safety 请求级绑定：BlockService / ReportService 每次解析新实例，注入来自容器的依赖
        $blockFirst = $this->container->get(BlockService::class);
        $blockSecond = $this->container->get(BlockService::class);
        self::assertNotSame($blockFirst, $blockSecond, 'BlockService 每次解析必须是新实例');
        self::assertSame($stubCache, self::property($blockFirst, 'cache'));
        self::assertSame($this->container->get(TargetRegistry::class), self::property($blockFirst, 'registry'));

        $reportFirst = $this->container->get(ReportService::class);
        $reportSecond = $this->container->get(ReportService::class);
        self::assertNotSame($reportFirst, $reportSecond, 'ReportService 每次解析必须是新实例');
        self::assertSame($this->container->get(TargetRegistry::class), self::property($reportFirst, 'registry'));
        self::assertSame($this->container->get(IdentityFacadeInterface::class), self::property($reportFirst, 'identity'));
    }

    public function testUserBlockCheckerInterfaceIsRequestScopedAndBridgesToBlockService(): void
    {
        $stubCache = (new ReflectionClass(BlockCache::class))->newInstanceWithoutConstructor();
        $this->container->bind(BlockCache::class, static fn (): BlockCache => $stubCache);

        self::assertFalse($this->container->isShared(UserBlockCheckerInterface::class), 'UserBlockCheckerInterface 是 Identity 契约的请求级 bind');
        $first = $this->container->get(UserBlockCheckerInterface::class);
        $second = $this->container->get(UserBlockCheckerInterface::class);
        self::assertNotSame($first, $second, 'UserBlockChecker 每次解析必须是新实例');
        self::assertInstanceOf(UserBlockChecker::class, $first);
        self::assertInstanceOf(BlockService::class, self::property($first, 'blocks'));
        self::assertSame($stubCache, self::property(self::property($first, 'blocks'), 'cache'));
    }

    public function testSafetyFacadeResolvesWithContainerDependencies(): void
    {
        $stubCache = (new ReflectionClass(BlockCache::class))->newInstanceWithoutConstructor();
        $this->container->bind(BlockCache::class, static fn (): BlockCache => $stubCache);

        self::assertFalse($this->container->isShared(SafetyFacadeInterface::class), 'SafetyFacadeInterface 必须是请求级 bind');
        $first = $this->container->get(SafetyFacadeInterface::class);
        $second = $this->container->get(SafetyFacadeInterface::class);
        self::assertNotSame($first, $second, 'SafetyFacade 每次解析必须是新实例');
        self::assertInstanceOf(SafetyFacade::class, $first);
        self::assertInstanceOf(BlockService::class, self::property($first, 'blocks'));
        self::assertSame($this->container->get(SensitiveWordFilter::class), self::property($first, 'sensitiveWords'));
        self::assertSame(
            $this->container->get(DeviceFingerprintService::class),
            self::property($first, 'fingerprints'),
            '设备指纹封禁经门面委托给无状态单例',
        );
    }

    public function testSafetyFacadeSurfaceCoversBlockContentAndDeviceDomains(): void
    {
        foreach (['isMutuallyBlocked', 'getMutuallyBlockedUserIds', 'filterAllowedUserIds', 'assertTextSafe', 'isDeviceBanned', 'banDevice', 'liftDeviceBan'] as $method) {
            self::assertTrue(method_exists(SafetyFacadeInterface::class, $method), "Facade 必须暴露 $method");
        }
    }

    public function testControllersGetConstructorDependenciesInjectedAndAreRebuiltPerRequest(): void
    {
        $stubStore = (new ReflectionClass(TicketStore::class))->newInstanceWithoutConstructor();
        $this->container->bind(TicketStore::class, static fn (): TicketStore => $stubStore);
        $stubCache = (new ReflectionClass(BlockCache::class))->newInstanceWithoutConstructor();
        $this->container->bind(BlockCache::class, static fn (): BlockCache => $stubCache);
        $this->container->bind(UserBlockCheckerInterface::class, static fn (): StubBlockChecker => new StubBlockChecker());

        foreach ([AuthController::class, MeController::class, PersonaController::class, DeviceController::class, PushAuthController::class, UserController::class, BlockController::class, ReportController::class] as $controller) {
            // controller_reuse=false：每次 make 都是新控制器实例，不存在进程级复用
            self::assertNotSame(
                $this->container->make($controller),
                $this->container->make($controller),
                "$controller 必须每请求重建",
            );
            foreach (self::constructorClassDependencies($controller) as $name => $abstract) {
                $resolved = self::property($this->container->make($controller), $name);
                if ($this->container->isShared($abstract)) {
                    self::assertSame($this->container->get($abstract), $resolved, "$controller::$name 必须来自容器单例");
                } else {
                    self::assertInstanceOf($abstract, $resolved, "$controller::$name 必须由容器注入");
                }
            }
        }
    }

    public function testPushAuthControllerHasNoResidentDependencies(): void
    {
        self::assertSame([], self::constructorClassDependencies(PushAuthController::class), 'PushAuthController 不得持有跨请求依赖');
    }

    /**
     * @return array<string, string> 构造函数中类类型参数：属性名 => 容器抽象（类名）
     * @throws ReflectionException 目标类不存在时
     */
    private static function constructorClassDependencies(string $class): array
    {
        $dependencies = [];
        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $dependencies[$parameter->getName()] = $type->getName();
            }
        }

        return $dependencies;
    }

    private static function property(object $object, string $name): mixed
    {
        return (new ReflectionProperty($object, $name))->getValue($object);
    }

    private static function putenv(string $key, string $value): void
    {
        putenv("$key=$value");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
}
