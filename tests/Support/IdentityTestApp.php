<?php

namespace tests\Support;

use app\bootstrap\Database;
use app\Modules\Identity\Facade\IdentityFacade;
use app\Modules\Identity\Model\UserSocialIdentity;
use app\Modules\Identity\Service\AccountService;
use app\Modules\Identity\Service\AuthService;
use app\Modules\Identity\Service\BannedIdentityService;
use app\Modules\Identity\Service\PersonaService;
use app\Modules\Identity\Service\PushDeviceService;
use app\Modules\Identity\Service\TicketStore;
use app\Modules\Identity\Service\TokenService;
use app\Modules\Identity\Social\SocialVerifier;
use Illuminate\Container\Container;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\RedisManager;
use RuntimeException;
use Illuminate\Support\Facades\DB;
use PDO;

/**
 * Identity 集成测试装配：真实 PostgreSQL / Redis，上游为桩 Provider。
 *
 * 连接参数只来自 IDENTITY_TEST_* 环境变量；未设置时不可用，默认的开发 / 生产库永远不会被碰到。
 */
final class IdentityTestApp
{
    /** 当前最新迁移版本（AddChatMemberPreferencesAndRecall，M10 私聊增强） */
    public const int MIGRATION_HEAD = 20261218060000;

    /** M10 之前的最后一个版本（AddDiscoveryPublicIndex，M8） */
    public const int MIGRATION_M8_HEAD = 20261217010000;

    /** 解除手机号登录之前的最后一个版本 */
    public const int MIGRATION_LEGACY_HEAD = 20261121010300;

    private static ?Connection $redis = null;

    /** @return array|null illuminate pgsql 连接配置；未配置测试库时返回 null */
    public static function database(): ?array
    {
        $host = self::env('IDENTITY_TEST_DB_HOST');
        $database = self::env('IDENTITY_TEST_DB_DATABASE');
        if ($host === '' || $database === '') {
            return null;
        }
        // 测试会重建整个 public schema，库名必须自证是一次性测试库
        if (!str_contains($database, 'test')) {
            throw new RuntimeException('IDENTITY_TEST_DB_DATABASE 必须包含 test：Identity 测试会重建 public schema');
        }

        return [
            'driver' => 'pgsql',
            'host' => $host,
            'port' => (int) (self::env('IDENTITY_TEST_DB_PORT') ?: 5432),
            'database' => $database,
            'username' => self::env('IDENTITY_TEST_DB_USERNAME'),
            'password' => self::env('IDENTITY_TEST_DB_PASSWORD'),
            'charset' => 'utf8',
            'prefix' => '',
            'schema' => 'public',
            'sslmode' => 'prefer',
            'options' => [PDO::ATTR_PERSISTENT => false],
        ];
    }

    /** @return array|null illuminate redis 连接配置；未配置时返回 null */
    public static function redisConfig(): ?array
    {
        $host = self::env('IDENTITY_TEST_REDIS_HOST');
        if ($host === '') {
            return null;
        }

        return [
            'host' => $host,
            'port' => (int) (self::env('IDENTITY_TEST_REDIS_PORT') ?: 6379),
            'password' => self::env('IDENTITY_TEST_REDIS_PASSWORD') ?: null,
            'database' => (int) (self::env('IDENTITY_TEST_REDIS_DB') ?: 0),
            'options' => ['prefix' => 'fogport:'],
        ];
    }

    /** 与 config/identity.php 默认值同结构的测试配置 */
    public static function config(): array
    {
        return [
            'terms_version' => '1.0',
            'privacy_version' => '1.0',
            'default_nickname' => '雾港用户',
            'ticket_ttl' => 300,
            'ban_marker_secret' => HttpKernel::BAN_MARKER_SECRET,
            'scoped_token_secret' => HttpKernel::SCOPED_TOKEN_SECRET,
            'persona_max_count' => 5,
            // allow_reauth 已从配置移除；AuthService 读取不到时按开放处理，需要收紧的用例自行注入
            'social' => ['providers' => ['wechat' => [], 'qq' => []]],
            'jwt' => [
                // 与 HttpKernel 注入运行时配置的值一致，这样服务级签发的 Token 也能通过真实中间件
                'secret' => HttpKernel::JWT_SECRET,
                'issuer' => 'fogport',
                'audience' => 'fogport-app',
                'access_ttl' => 900,
                'refresh_ttl' => 2592000,
            ],
        ];
    }

    /** 注册 Illuminate Database（Capsule），每个进程一次 */
    public static function boot(): void
    {
        static $booted = false;
        if (!$booted) {
            $booted = true;
            Database::register(['pgsql' => self::database()], 'pgsql');
        }
    }

    /** DDL 之后 PDO 的服务端预编译语句会失效，断开让下一次查询重新建连 */
    public static function reconnect(): void
    {
        DB::disconnect('pgsql');
    }

    public static function redis(): Connection
    {
        if (self::$redis === null) {
            /** @noinspection PhpParamsInspection Illuminate 11 RedisManager 只需基础容器即可建立常规 PhpRedis 连接。 */
            self::$redis = (new RedisManager(new Container(), 'phpredis', ['default' => self::redisConfig()]))->connection();
        }

        return self::$redis;
    }

    /** @return array{tokens: TokenService, tickets: TicketStore, verifier: SocialVerifier, providers: array<string, StubSocialProvider>, auth: AuthService, account: AccountService, bannedIdentities: BannedIdentityService, personas: PersonaService, devices: PushDeviceService, facade: IdentityFacade} */
    public static function services(): array
    {
        $config = self::config();
        $tokens = TokenService::fromConfig($config['jwt']);
        $tickets = new TicketStore(static fn (): Connection => self::redis(), $config['ticket_ttl']);
        $providers = [
            UserSocialIdentity::PROVIDER_WECHAT => new StubSocialProvider(UserSocialIdentity::PROVIDER_WECHAT),
            UserSocialIdentity::PROVIDER_QQ => new StubSocialProvider(UserSocialIdentity::PROVIDER_QQ),
        ];
        $verifier = new SocialVerifier($providers);
        $bannedIdentities = new BannedIdentityService($config['ban_marker_secret']);
        $personas = new PersonaService($config['persona_max_count']);
        $devices = new PushDeviceService();

        return [
            'tokens' => $tokens,
            'tickets' => $tickets,
            'verifier' => $verifier,
            'providers' => $providers,
            'auth' => new AuthService($config, $tokens, $tickets, $verifier, $bannedIdentities),
            'account' => new AccountService($tokens, $tickets, $verifier, $bannedIdentities, new StubBlockChecker()),
            'bannedIdentities' => $bannedIdentities,
            'personas' => $personas,
            'devices' => $devices,
            'facade' => new IdentityFacade($personas, $devices, $tokens, $bannedIdentities),
        ];
    }

    private static function env(string $key): string
    {
        $value = getenv($key);

        return $value === false ? '' : $value;
    }
}
