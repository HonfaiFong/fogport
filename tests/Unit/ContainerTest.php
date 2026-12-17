<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Modules\Can\Controller\CanController;
use app\Modules\Can\Controller\CommentController;
use app\Modules\Can\Controller\DiscoveryController;
use app\Modules\Can\Controller\LikeController;
use app\Modules\Can\Controller\MyContentController;
use app\Modules\Can\Controller\SeaController;
use app\Modules\Can\Facade\CanChatFacadeInterface;
use app\Modules\Can\Facade\CanNotificationFacadeInterface;
use app\Modules\Can\Service\CanPool;
use app\Modules\Can\Service\CanService;
use app\Modules\Can\Service\CommentService;
use app\Modules\Can\Service\DiscoveryService;
use app\Modules\Can\Service\LikeService;
use app\Modules\Can\Service\MyContentService;
use app\Modules\Chat\Controller\ConversationController;
use app\Modules\Chat\Controller\MessageController;
use app\Modules\Chat\Controller\PushAuthController;
use app\Modules\Chat\Service\ChatRealtimeService;
use app\Modules\Chat\Service\ConversationService;
use app\Modules\Chat\Service\MessageService;
use app\Modules\Notification\Controller\NotificationController;
use app\Modules\Notification\Service\NotificationRealtimeService;
use app\Modules\Notification\Service\NotificationService;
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
use app\Modules\Safety\Service\BlockService;
use app\Modules\Safety\Service\DeviceFingerprintService;
use app\Modules\Safety\Service\ModerationService;
use app\Modules\Safety\Service\NullModerationProvider;
use app\Modules\Safety\Service\ReportService;
use app\Modules\Safety\Service\SensitiveWordFilter;
use app\Modules\Safety\Service\TargetRegistry;
use app\support\Realtime\RealtimePusher;
use Illuminate\Container\Container;
use InvalidArgumentException;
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
 * - 请求级服务 bind：isShared=false，每次解析构建新实例（TicketStore 只在实际读写时取 Redis 连接）；
 * - 控制器在 controller_reuse=false 下每请求经 make() 重建，构造函数依赖由容器自动装配。
 *
 * 不触碰真实 Redis / PostgreSQL：TicketStore 通过延迟 Closure 在构造期不触发 Redis 连接，
 * 涉及 Identity 契约的 UserBlockCheckerInterface 用恒 false 桩替换；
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
        BlockService::class,
        ReportService::class,
        ModerationProviderInterface::class,
        ModerationService::class,
        SafetyFacadeInterface::class,
        UserBlockCheckerInterface::class,
        CanPool::class,
        CanService::class,
        CommentService::class,
        LikeService::class,
        MyContentService::class,
        DiscoveryService::class,
        CanChatFacadeInterface::class,
        ConversationService::class,
        MessageService::class,
        ChatRealtimeService::class,
        CanNotificationFacadeInterface::class,
        NotificationService::class,
        NotificationRealtimeService::class,
    ];

    /** @var list<string> config/container.php 中声明的请求级绑定 */
    private const array REQUEST_SCOPED = [
        TicketStore::class,
        AuthService::class,
        AccountService::class,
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
        foreach ([PersonaService::class, PushDeviceService::class, RealtimePusher::class, BannedIdentityService::class, TargetRegistry::class, SensitiveWordFilter::class, DeviceFingerprintService::class, BlockService::class, ReportService::class, ModerationService::class, CanPool::class, CanService::class, CommentService::class, LikeService::class, MyContentService::class, DiscoveryService::class, CanNotificationFacadeInterface::class, NotificationService::class, NotificationRealtimeService::class, ConversationService::class, MessageService::class, ChatRealtimeService::class] as $abstract) {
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
        $first = $this->container->get(AuthService::class);
        $second = $this->container->get(AuthService::class);
        self::assertNotSame($first, $second, 'AuthService 每次解析必须是新实例');
        self::assertInstanceOf(TicketStore::class, self::property($first, 'tickets'));
        self::assertInstanceOf(TicketStore::class, self::property($second, 'tickets'));
        self::assertNotSame(self::property($first, 'tickets'), self::property($second, 'tickets'), 'TicketStore 必须每请求重建');

        $accountFirst = $this->container->get(AccountService::class);
        $accountSecond = $this->container->get(AccountService::class);
        self::assertNotSame($accountFirst, $accountSecond, 'AccountService 每次解析必须是新实例');

        // 请求级服务内注入的无状态依赖仍是同一批单例
        self::assertSame($this->container->get(TokenService::class), self::property($first, 'tokens'));
        self::assertSame($this->container->get(SocialVerifier::class), self::property($first, 'social'));
        self::assertSame($this->container->get(BannedIdentityService::class), self::property($first, 'bannedIdentities'));

        // Safety 的 BlockService / ReportService 已是无状态单例：依赖全部来自容器
        self::assertSame($this->container->get(TargetRegistry::class), self::property($this->container->get(BlockService::class), 'registry'));
        self::assertSame($this->container->get(TargetRegistry::class), self::property($this->container->get(ReportService::class), 'registry'));
        self::assertSame($this->container->get(IdentityFacadeInterface::class), self::property($this->container->get(ReportService::class), 'identity'));
    }

    public function testUserBlockCheckerInterfaceIsStatelessSingletonBridgingToBlockService(): void
    {
        self::assertTrue($this->container->isShared(UserBlockCheckerInterface::class), 'UserBlockCheckerInterface 是 Identity 契约的无状态单例');
        $first = $this->container->get(UserBlockCheckerInterface::class);
        self::assertSame($first, $this->container->get(UserBlockCheckerInterface::class), 'UserBlockChecker 必须复用同一实例');
        self::assertInstanceOf(UserBlockChecker::class, $first);
        self::assertInstanceOf(BlockService::class, self::property($first, 'blocks'));
        self::assertSame($this->container->get(BlockService::class), self::property($first, 'blocks'));
    }

    public function testSafetyFacadeResolvesWithContainerDependencies(): void
    {
        self::assertTrue($this->container->isShared(SafetyFacadeInterface::class), 'SafetyFacadeInterface 必须是无状态单例');
        $facade = $this->container->get(SafetyFacadeInterface::class);
        self::assertSame($facade, $this->container->get(SafetyFacadeInterface::class), 'SafetyFacade 必须复用同一实例');
        self::assertInstanceOf(SafetyFacade::class, $facade);
        self::assertInstanceOf(BlockService::class, self::property($facade, 'blocks'));
        self::assertSame($this->container->get(SensitiveWordFilter::class), self::property($facade, 'sensitiveWords'));
        self::assertSame(
            $this->container->get(DeviceFingerprintService::class),
            self::property($facade, 'fingerprints'),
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
        $this->container->bind(UserBlockCheckerInterface::class, static fn (): StubBlockChecker => new StubBlockChecker());

        foreach ([AuthController::class, MeController::class, PersonaController::class, DeviceController::class, PushAuthController::class, UserController::class, BlockController::class, ReportController::class, SeaController::class, CanController::class, CommentController::class, DiscoveryController::class, LikeController::class, MyContentController::class, NotificationController::class, ConversationController::class, MessageController::class] as $controller) {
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

    public function testDiscoveryAllowedSeaIdsConfigValidatesStrictlyAndDeduplicates(): void
    {
        self::assertSame([], DiscoveryService::parseAllowedSeaIds([]));
        self::assertSame([1, 2, 32767], DiscoveryService::parseAllowedSeaIds([1, 2, 32767]));
        self::assertSame([2, 1], DiscoveryService::parseAllowedSeaIds([2, 1, 2, 1]));

        $invalidConfigs = [
            '布尔值 true' => [true],
            '布尔值 false' => [false],
            '浮点数' => [1.9],
            '数字前缀字符串' => ['9001oops'],
            '逗号字符串元素' => ['1,2'],
            '纯数字字符串' => ['1'],
            '嵌套数组' => [[9002]],
            '关联数组（非列表）' => ['a' => 1],
            '非连续下标数组（非列表）' => [1 => 2],
            '零值越界' => [0],
            '负值越界' => [-1],
            '超出 SMALLINT 上限' => [32768],
            'null 配置' => null,
            '标量字符串配置' => '1,2',
        ];
        foreach ($invalidConfigs as $label => $raw) {
            try {
                DiscoveryService::parseAllowedSeaIds($raw);
                self::fail("非法配置「{$label}」必须抛出 InvalidArgumentException");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // 验证容器装配闭包确实对 config('can.discovery.allowed_sea_ids') 应用了严格校验
        $configProp = new ReflectionProperty(Config::class, 'config');
        $flatCacheProp = new ReflectionProperty(Config::class, 'flatCache');
        /** @var array<string, mixed> $originalConfig */
        $originalConfig = $configProp->getValue();
        try {
            $mutated = $originalConfig;
            $mutated['can']['discovery']['allowed_sea_ids'] = [true];
            $configProp->setValue(null, $mutated);
            $flatCacheProp->setValue(null, []);
            $this->container->forgetInstance(DiscoveryService::class);

            $this->expectException(InvalidArgumentException::class);
            $this->container->get(DiscoveryService::class);
        } finally {
            $configProp->setValue(null, $originalConfig);
            $flatCacheProp->setValue(null, []);
            $this->container->forgetInstance(DiscoveryService::class);
        }
    }

    public function testRecallWindowSecondsConfigValidatesStrictly(): void
    {
        // 校验收敛在 MessageService 构造唯一入口：直接实例化非法值（布尔 / 数字字符串 / 浮点 / 非正值 / null）
        // 一律在构造期抛 InvalidArgumentException，不允许带病实例
        $invalidConfigs = [
            '布尔值 true' => true,
            '布尔值 false' => false,
            '数字字符串' => '120',
            '数字前缀字符串' => '120abc',
            '浮点数' => 120.5,
            '零值' => 0,
            '负值' => -120,
            'null 配置' => null,
            '数组配置' => [120],
        ];
        foreach ($invalidConfigs as $label => $raw) {
            try {
                new MessageService(
                    $this->container[IdentityFacadeInterface::class],
                    $this->container[SafetyFacadeInterface::class],
                    $this->container[ConversationService::class],
                    $this->container[ChatRealtimeService::class],
                    $raw,
                    true,
                );
                self::fail("非法配置「{$label}」必须抛出 InvalidArgumentException");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // 容器装配闭包对 config('chat.recall_window_seconds') 应用同一严格校验；
        // 非法配置让 MessageService 解析直接失败（启动期暴露，不带病运行）
        $configProp = new ReflectionProperty(Config::class, 'config');
        $flatCacheProp = new ReflectionProperty(Config::class, 'flatCache');
        /** @var array<string, mixed> $originalConfig */
        $originalConfig = $configProp->getValue();
        try {
            $mutated = $originalConfig;
            $mutated['chat']['recall_window_seconds'] = '120';
            $configProp->setValue(null, $mutated);
            $flatCacheProp->setValue(null, []);
            $this->container->forgetInstance(MessageService::class);

            $this->expectException(InvalidArgumentException::class);
            $this->container->get(MessageService::class);
        } finally {
            $configProp->setValue(null, $originalConfig);
            $flatCacheProp->setValue(null, []);
            $this->container->forgetInstance(MessageService::class);
        }
    }

    public function testRecallEnabledConfigValidatesStrictlyAndDefaultsToOff(): void
    {
        // 撤回写开关只接受严格布尔：数字 / 数字字符串 / null / 数组在构造期即抛 InvalidArgumentException
        foreach (['整数' => 1, '字符串 true' => 'true', 'null 配置' => null, '浮点数' => 1.0, '数组配置' => [true]] as $label => $raw) {
            try {
                new MessageService(
                    $this->container[IdentityFacadeInterface::class],
                    $this->container[SafetyFacadeInterface::class],
                    $this->container[ConversationService::class],
                    $this->container[ChatRealtimeService::class],
                    120,
                    $raw,
                );
                self::fail("非法撤回开关「{$label}」必须抛出 InvalidArgumentException");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // 装配默认值来自真实 config/chat.php：上线前必须保持关闭（原文留存与举报政策待确认）
        $messages = $this->container->get(MessageService::class);
        self::assertFalse(self::property($messages, 'recallEnabled'), 'chat.recall_enabled 上线前必须默认 false');
    }

    public function testChatMessageServicesGetContainerWiredDependencies(): void
    {
        // 组合根注入的就是容器里的那批单例（MessageService 另带严格校验后的撤回窗口 / 写开关标量）
        self::assertSame(
            $this->container->get(ChatRealtimeService::class),
            self::property($this->container->get(ConversationService::class), 'realtime'),
        );
        $messages = $this->container->get(MessageService::class);
        self::assertSame($this->container->get(ConversationService::class), self::property($messages, 'conversations'));
        self::assertSame($this->container->get(ChatRealtimeService::class), self::property($messages, 'realtime'));
        self::assertSame(120, self::property($messages, 'recallWindowSeconds'));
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
