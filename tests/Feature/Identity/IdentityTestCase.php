<?php

namespace tests\Feature\Identity;

use JsonException;
use app\exception\BusinessException;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use app\Modules\Identity\Service\AccountService;
use app\Modules\Identity\Service\AuthService;
use app\Modules\Identity\Service\BannedIdentityService;
use app\Modules\Identity\Service\PersonaService;
use app\Modules\Identity\Service\PushDeviceService;
use app\Modules\Identity\Service\TicketStore;
use app\Modules\Identity\Service\TokenService;
use app\Modules\Identity\Social\SocialVerifier;
use Illuminate\Support\Facades\DB;
use Phinx\Config\Config;
use Phinx\Migration\Manager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use tests\Support\IdentityTestApp;
use tests\Support\StubSocialProvider;

/**
 * Identity 集成测试基类：真实 PostgreSQL + Redis，上游为桩。
 *
 * 只有显式配置 IDENTITY_TEST_* 环境变量时才运行（否则整类跳过），测试库库名必须包含 test，
 * 因此默认的开发 / 生产库永远不会被清空。
 */
abstract class IdentityTestCase extends TestCase
{
    protected TokenService $tokens;
    protected TicketStore $tickets;
    protected SocialVerifier $verifier;
    /** @var array<string, StubSocialProvider> */
    protected array $providers;
    protected AuthService $auth;
    protected AccountService $account;
    protected BannedIdentityService $bannedIdentities;
    protected PersonaService $personas;
    protected PushDeviceService $devices;
    protected IdentityFacadeInterface $facade;

    public static function setUpBeforeClass(): void
    {
        if (IdentityTestApp::database() === null || IdentityTestApp::redisConfig() === null) {
            static::markTestSkipped('未配置 IDENTITY_TEST_DB_* 与 IDENTITY_TEST_REDIS_* 环境变量，跳过需要真实 PostgreSQL / Redis 的测试');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        IdentityTestApp::boot();
        static::migrate();
        // 封禁标记、Safety、Can、Chat 与 Notification 的表都故意不关联 users（跨模块零外键），必须独立清空。
        DB::statement('TRUNCATE TABLE users, banned_identity_markers, user_blocks, reports, banned_fingerprints, seas, cans, can_participants, comments, can_likes, conversations, conversation_members, messages, notifications, announcements, announcement_reads, account_deletions, media_assets, flash_requests, pending_pool_removals, block_revisions, media_cleanup CASCADE');

        $services = IdentityTestApp::services();
        [
            'tokens' => $this->tokens,
            'tickets' => $this->tickets,
            'verifier' => $this->verifier,
            'providers' => $this->providers,
            'auth' => $this->auth,
            'account' => $this->account,
            'bannedIdentities' => $this->bannedIdentities,
            'personas' => $this->personas,
            'devices' => $this->devices,
            'facade' => $this->facade,
        ] = $services;
    }

    /**
     * 走完整的 挑战 → 登录 → 注册 流程，返回 register() 的响应数组
     *
     * @throws JsonException
     */
    protected function registerVia(string $provider = 'wechat', string $credential = 'alice'): array
    {
        $challenge = $this->auth->createChallenge($provider, TicketStore::PURPOSE_LOGIN, null, null)['challenge'];
        $ticket = $this->auth->socialLogin($provider, $challenge, $credential)['registration_ticket'];
        $config = IdentityTestApp::config();

        return $this->auth->register($ticket, $config['terms_version'], $config['privacy_version'])['data'];
    }

    /**
     * 已注册身份直接登录（挑战 → 登录），返回 socialLogin() 的响应数组
     *
     * @throws JsonException
     */
    protected function loginVia(string $provider = 'wechat', string $credential = 'alice'): array
    {
        $challenge = $this->auth->createChallenge($provider, TicketStore::PURPOSE_LOGIN, null, null)['challenge'];

        return $this->auth->socialLogin($provider, $challenge, $credential);
    }

    /**
     * 已登录用户走 挑战 → reauth 流程拿到操作票据（票据只能用于 $action：绑定或注销）
     *
     * @throws JsonException
     */
    protected function reauthTicket(
        array $session,
        string $provider = 'wechat',
        string $credential = 'alice',
        string $action = TicketStore::ACTION_BIND,
    ): string {
        $userId = $session['user']['id'];
        $sid = $this->sidOf($session);
        $challenge = $this->auth->createChallenge($provider, TicketStore::PURPOSE_REAUTH, $userId, $sid)['challenge'];

        return $this->auth->reauth($provider, $challenge, $credential, $userId, $sid, $action)['reauth_ticket'];
    }

    /** Access Token 的 sid 即会话 ID */
    protected function sidOf(array $session): string
    {
        return $this->tokens->parseAccessToken($session['access_token'])[1];
    }

    protected function ban(string $userId): void
    {
        DB::table('users')->where('id', $userId)->update(['status' => 3]);
    }

    protected function assertBusinessError(callable $callback, int $code, int $httpStatus, string $message = ''): void
    {
        try {
            $callback();
        } catch (BusinessException $e) {
            $this->assertSame($code, $e->getCode(), $message ?: '错误码不符：' . $e->getMessage());
            $this->assertSame($httpStatus, $e->getHttpStatus(), $message ?: 'HTTP 状态不符');
            return;
        }
        $this->fail($message ?: '期望抛出 BusinessException');
    }

    protected static function rowCount(string $table): int
    {
        return DB::table($table)->count();
    }

    protected static function migrate(?int $target = null): void
    {
        static::phinx()->migrate('test', $target);
    }

    protected static function rollbackTo(int $target): void
    {
        static::phinx()->rollback('test', $target, false, false);
    }

    protected static function resetSchema(): void
    {
        DB::statement('DROP SCHEMA public CASCADE');
        DB::statement('CREATE SCHEMA public');
        IdentityTestApp::reconnect();
        static::migrate();
    }

    /** information_schema 里是否存在的列数（0 / 1） */
    protected static function columnCount(string $table, string $column): int
    {
        return DB::table('information_schema.columns')
            ->where('table_schema', 'public')->where('table_name', $table)->where('column_name', $column)
            ->count();
    }

    protected static function indexCount(string $index): int
    {
        return DB::table('pg_indexes')->where('schemaname', 'public')->where('indexname', $index)->count();
    }

    private static function phinx(): Manager
    {
        $db = IdentityTestApp::database();

        return new Manager(new Config([
            'paths' => ['migrations' => dirname(__DIR__, 3) . '/database/migrations'],
            'environments' => [
                'default_migration_table' => 'phinxlog',
                'default_environment' => 'test',
                'test' => [
                    'adapter' => 'pgsql',
                    'host' => $db['host'],
                    'name' => $db['database'],
                    'user' => $db['username'],
                    'pass' => $db['password'],
                    'port' => $db['port'],
                    'charset' => 'utf8',
                    'schema' => 'public',
                ],
            ],
        ]), new ArrayInput([]), new BufferedOutput(OutputInterface::VERBOSITY_SILENT, false));
    }

    protected function expireDeletionPeriod(): void
    {
        \app\Modules\Identity\Model\User::query()->whereNotNull('purge_at')
            ->update(['purge_at' => '2000-01-01T00:00:00Z']);
        $this->account->finalizeDue();
    }
}
