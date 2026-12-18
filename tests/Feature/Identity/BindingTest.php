<?php

namespace tests\Feature\Identity;

use JsonException;
use Random\RandomException;
use app\exception\ErrorCode;
use app\Modules\Identity\Service\AuthService;
use app\Modules\Identity\Service\TicketStore;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use tests\Support\IdentityTestApp;
use Webman\Event\Event;

/**
 * 重新验证、绑定（含冲突）、注销与重注册（真实 PostgreSQL + Redis，上游为桩）。
 */
final class BindingTest extends IdentityTestCase
{
    /** @throws JsonException */
    public function testReauthMustDeclareBindOrDeleteAndMapToOwnExistingBinding(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $sid = $this->sidOf($session);
        $reauth = fn (string $credential, string $action): array => $this->auth->reauth(
            'wechat', $this->auth->createChallenge('wechat', TicketStore::PURPOSE_REAUTH, $userId, $sid)['challenge'], $credential, $userId, $sid, $action,
        );

        // 用途必须是 bind / delete 之一
        $this->assertBusinessError(fn () => $reauth('alice', 'login'), ErrorCode::INVALID_PARAM, 400);
        $this->assertBusinessError(fn () => $reauth('alice', ''), ErrorCode::INVALID_PARAM, 400);

        // 凭据对应的不是本人绑定的那个身份
        $this->assertBusinessError(fn () => $reauth('mallory', TicketStore::ACTION_BIND), ErrorCode::FORBIDDEN, 403, '平台凭据必须映射到本人已有绑定');

        // 尚未绑定的平台不能用于重新验证
        $this->assertBusinessError(fn () => $this->reauthTicket($session, 'qq'), ErrorCode::FORBIDDEN, 403);

        $result = $reauth('alice', TicketStore::ACTION_DELETE);
        $this->assertSame(['reauth_ticket', 'expires_in'], array_keys($result));
        $this->assertSame(300, $result['expires_in']);
    }

    public function testQqReauthIsEnabledByDefaultAndCanBeDisabledWithoutContactingUpstream(): void
    {
        $session = $this->registerVia('qq', 'alice-qq');
        $this->assertNotSame('', $this->reauthTicket($session, 'qq', 'alice-qq'));

        $config = IdentityTestApp::config();
        $config['social']['providers']['qq']['allow_reauth'] = false;
        $restricted = new AuthService($config, $this->tokens, $this->tickets, $this->verifier, $this->bannedIdentities);
        $userId = $session['user']['id'];
        $sid = $this->sidOf($session);
        $challenge = $restricted->createChallenge('qq', TicketStore::PURPOSE_REAUTH, $userId, $sid)['challenge'];

        $this->assertBusinessError(
            fn () => $restricted->reauth('qq', $challenge, 'alice-qq', $userId, $sid, TicketStore::ACTION_DELETE),
            ErrorCode::FORBIDDEN, 403,
        );
        $this->assertSame(['alice-qq', 'alice-qq'], $this->providers['qq']->verified);
    }

    public function testReauthAllowsMissingPolicyAndWritesTicketOnlyAfterCommit(): void
    {
        $session = $this->registerVia('qq', 'alice-qq');
        $userId = $session['user']['id'];
        $sid = $this->sidOf($session);
        $challenge = $this->auth->createChallenge('qq', TicketStore::PURPOSE_REAUTH, $userId, $sid)['challenge'];
        $config = IdentityTestApp::config();
        unset($config['social']['providers']['qq']['allow_reauth']);

        $redis = IdentityTestApp::redis();
        $observed = $this->createMock(PhpRedisConnection::class);
        $observed->expects($this->once())->method('eval')
            ->willReturnCallback(static function (...$args) use ($redis) {
                /** @noinspection PhpPossiblePolymorphicInvocationInspection Illuminate Connection 经 __call 转发 phpredis 命令。 */
                return $redis->eval(...$args);
            });
        $observed->expects($this->once())->method('command')
            ->willReturnCallback(function (string $method, array $arguments) use ($redis): mixed {
                $this->assertSame(0, DB::connection()->transactionLevel(), '签发重验票据时 PostgreSQL 事务必须已提交');
                $this->assertSame('setex', $method);
                return $redis->command($method, $arguments);
            });
        $tickets = new TicketStore(static fn () => $observed, $config['ticket_ttl']);
        $auth = new AuthService($config, $this->tokens, $tickets, $this->verifier, $this->bannedIdentities);
        $result = $auth->reauth('qq', $challenge, 'alice-qq', $userId, $sid, TicketStore::ACTION_DELETE);

        $this->assertSame([
            'user_id' => $userId, 'sid' => $sid, 'action' => TicketStore::ACTION_DELETE,
        ], $this->tickets->consume(TicketStore::KIND_REAUTH, $result['reauth_ticket']));
    }

    public static function invalidatedReauthSessions(): array
    {
        return [
            '退出当前会话' => ['logout', ErrorCode::TOKEN_REVOKED, 401],
            '全端退出' => ['logout-all', ErrorCode::TOKEN_REVOKED, 401],
            '封禁账号' => ['ban', ErrorCode::ACCOUNT_BANNED, 403],
        ];
    }

    #[DataProvider('invalidatedReauthSessions')]
    public function testReauthIsRejectedWhenAccountOrSessionChangesWhileWaitingForUpstream(string $change, int $code, int $status): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $sid = $this->sidOf($session);
        $this->providers['wechat']->onVerify = function () use ($change, $userId, $sid): void {
            $this->assertSame(0, DB::connection()->transactionLevel(), '上游等待必须在事务外');
            match ($change) {
                'logout' => $this->tokens->revoke($userId, $sid),
                'logout-all' => $this->tokens->revokeAll($userId),
                'ban' => $this->facade->banUser($userId, 'moderation'),
            };
        };

        $this->assertBusinessError(
            fn () => $this->reauthTicket($session),
            $code, $status, '上游返回后失效的账号或会话不得拿到重验票据',
        );
        $this->assertSame(['alice', 'alice'], $this->providers['wechat']->verified);
    }

    /** @throws JsonException */
    public function testReauthTicketIsBoundToSessionActionAndSingleUse(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $sid = $this->sidOf($session);
        $otherSid = $this->sidOf($this->loginVia());
        $bind = fn (string $ticket, ?string $sessionId = null) => $this->account->bind(
            $userId, $sessionId ?? $sid, 'qq', $ticket, $this->bindChallenge($userId, $sessionId ?? $sid, 'qq'), 'alice-qq',
        );
        $remove = fn (string $ticket) => $this->account->delete($userId, $sid, $ticket);

        // 另一会话不能使用这张票据；上一步的失败已经把票据作废
        $ticket = $this->reauthTicket($session);
        $this->assertBusinessError(fn () => $bind($ticket, $otherSid), ErrorCode::SOCIAL_TICKET_INVALID, 400, '票据绑定了发起重新验证的那个会话');
        $this->assertBusinessError(fn () => $bind($ticket), ErrorCode::SOCIAL_TICKET_INVALID, 400, '被错误尝试过的票据已经作废');

        // 用途：为注销签发的票据不能用来绑定，为绑定签发的票据不能用来注销
        $ticket = $this->reauthTicket($session, 'wechat', 'alice', TicketStore::ACTION_DELETE);
        $this->assertBusinessError(fn () => $bind($ticket), ErrorCode::SOCIAL_TICKET_INVALID, 400, '注销用途的票据不能绑定');
        $ticket = $this->reauthTicket($session);
        $this->assertBusinessError(fn () => $remove($ticket), ErrorCode::SOCIAL_TICKET_INVALID, 400, '绑定用途的票据不能注销');
        $this->assertSame(1, self::rowCount('users'), '用途不符的尝试不能注销账号');
        $this->assertSame(1, self::rowCount('user_social_identities'), '用途不符的尝试不能写入绑定');

        // 正常使用一次
        $this->account->bind($userId, $sid, 'qq', $this->reauthTicket($session), $this->bindChallenge($userId, $sid, 'qq'), 'alice-qq');
        $this->assertSame(['qq', 'wechat'], array_column($this->account->identities($userId)['identities'], 'provider'));
    }

    /** @throws JsonException */
    public function testBindIsIdempotentForSameIdentityAndConflictsForAnother(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $sid = $this->sidOf($session);
        $bind = fn (string $provider, string $credential): array => $this->account->bind(
            $userId, $sid, $provider, $this->reauthTicket($session), $this->bindChallenge($userId, $sid, $provider), $credential,
        );

        $this->assertSame(['wechat'], array_column($bind('wechat', 'alice')['identities'], 'provider'), '与当前同一身份重复绑定幂等成功');
        $this->assertBusinessError(fn () => $bind('wechat', 'alice-2'), ErrorCode::SOCIAL_IDENTITY_CONFLICT, 409, '同平台另一身份冲突');
        $this->assertSame(1, self::rowCount('user_social_identities'), '冲突不能留下绑定');

        $this->assertSame(['qq', 'wechat'], array_column($bind('qq', 'alice-qq')['identities'], 'provider'));
        $this->assertSame(['qq', 'wechat'], array_column($bind('qq', 'alice-qq')['identities'], 'provider'), 'qq 同一身份重复绑定幂等');
        $this->assertSame(['provider', 'linked_at'], array_keys($this->account->identities($userId)['identities'][0]));
        $this->assertBusinessError(fn () => $bind('qq', 'alice-qq-2'), ErrorCode::SOCIAL_IDENTITY_CONFLICT, 409);
    }

    /** @throws JsonException */
    public function testIdentityBoundToAnotherAccountIsRejected(): void
    {
        $this->registerVia('wechat', 'shared');
        $session = $this->registerVia('qq', 'bob');
        $userId = $session['user']['id'];
        $sid = $this->sidOf($session);

        // bob 没有微信绑定，想把 alice 的微信身份绑到自己账号上
        $this->assertBusinessError(
            fn () => $this->account->bind(
                $userId, $sid, 'wechat',
                $this->reauthTicket($session, 'qq', 'bob'), $this->bindChallenge($userId, $sid, 'wechat'), 'shared',
            ),
            ErrorCode::SOCIAL_IDENTITY_CONFLICT, 409,
        );
        $this->assertSame(['qq'], array_column($this->account->identities($userId)['identities'], 'provider'));
        $this->assertSame(2, self::rowCount('user_social_identities'));
    }

    /** @throws JsonException */
    public function testBindWithRejectedCredentialBurnsBothTickets(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $sid = $this->sidOf($session);
        $ticket = $this->reauthTicket($session);
        $challenge = $this->bindChallenge($userId, $sid, 'qq');

        $this->assertBusinessError(
            fn () => $this->account->bind($userId, $sid, 'qq', $ticket, $challenge, 'reject:bad-token'),
            ErrorCode::SOCIAL_CREDENTIAL_REJECTED, 400,
        );
        // 平台拒绝之后票据与挑战都已作废，必须重新走一次重新验证
        $this->assertBusinessError(
            fn () => $this->account->bind($userId, $sid, 'qq', $ticket, $challenge, 'alice-qq'),
            ErrorCode::SOCIAL_CHALLENGE_INVALID, 400,
        );
        $this->assertSame(1, self::rowCount('user_social_identities'));
    }

    public static function sessionEndMethods(): array
    {
        return ['只退出当前会话' => ['revoke'], '全端退出' => ['revokeAll']];
    }

    /**
     * 票据与挑战都已通过校验，失效发生在等待上游期间
     *
     * @throws JsonException
     */
    #[DataProvider('sessionEndMethods')]
    public function testBindIsRejectedWhenSessionEndsWhileWaitingForUpstream(string $method): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $sid = $this->sidOf($session);
        $this->providers['qq']->onVerify = function () use ($method, $userId, $sid): void {
            $this->tokens->{$method}($userId, $sid);
        };

        $this->assertBusinessError(
            fn () => $this->account->bind($userId, $sid, 'qq', $this->reauthTicket($session), $this->bindChallenge($userId, $sid, 'qq'), 'alice-qq'),
            ErrorCode::TOKEN_REVOKED, 401, '等待上游期间会话失效后不能写入绑定',
        );
        $this->assertSame(['alice-qq'], $this->providers['qq']->verified, '上游确实已被调用');
        $this->assertSame(1, self::rowCount('user_social_identities'), '不能留下绑定');
    }

    /** @throws JsonException */
    public function testBindIsRejectedWhenAccountIsBannedWhileWaitingForUpstream(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $sid = $this->sidOf($session);
        $this->providers['qq']->onVerify = fn () => $this->ban($userId);

        $this->assertBusinessError(
            fn () => $this->account->bind($userId, $sid, 'qq', $this->reauthTicket($session), $this->bindChallenge($userId, $sid, 'qq'), 'alice-qq'),
            ErrorCode::ACCOUNT_BANNED, 403, '等待上游期间被封禁后不能写入绑定',
        );
        $this->assertSame(['alice-qq'], $this->providers['qq']->verified);
        $this->assertSame(1, self::rowCount('user_social_identities'));
    }

    /** @throws JsonException */
    public function testDeleteRequiresDeletePurposeReauthTicketAndCascadesAllIdentityData(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $sid = $this->sidOf($session);

        $this->assertBusinessError(
            fn () => $this->account->delete($userId, $sid, self::randomNonce()),
            ErrorCode::SOCIAL_TICKET_INVALID, 400, '没有有效票据不能注销',
        );

        DB::table('personas')->insert([
            'id' => '019a0000-0000-7000-8000-0000000000a1', 'user_id' => $userId, 'alias_name' => '分身', 'created_at' => '2026-12-01 00:00:00+00',
        ]);
        DB::table('user_push_devices')->insert([
            'id' => '019a0000-0000-7000-8000-0000000000a2', 'user_id' => $userId, 'platform' => 'ios', 'vendor' => 'apns',
            'push_token' => 'tok', 'device_id' => 'dev-1', 'updated_at' => '2026-12-01 00:00:00+00',
        ]);
        $this->loginVia();
        $this->assertSame(2, self::rowCount('user_refresh_tokens'));

        $this->account->delete($userId, $sid, $this->reauthTicket($session, 'wechat', 'alice', TicketStore::ACTION_DELETE));
        $this->expireDeletionPeriod();

        foreach (['users', 'personas', 'user_push_devices', 'user_refresh_tokens', 'user_social_identities'] as $table) {
            $this->assertSame(0, self::rowCount($table), "$table 应随账号级联删除");
        }
        $this->assertBusinessError(fn () => $this->tokens->authenticate($session['access_token']), ErrorCode::TOKEN_REVOKED, 401, '注销后旧 Access Token 失效');
    }

    /** @throws JsonException */
    public function testVerifiedLoginCancelsPendingDeletion(): void
    {
        $first = $this->registerVia();
        $id = $first['user']['id'];
        $this->account->delete($id, $this->sidOf($first), $this->reauthTicket($first, 'wechat', 'alice', TicketStore::ACTION_DELETE));
        $this->assertNotNull(DB::table('users')->where('id', $id)->value('purge_at'));
        $this->assertBusinessError(fn () => $this->tokens->authenticate($first['access_token']), ErrorCode::TOKEN_REVOKED, 401);
        $this->assertSame($id, $this->loginVia()['user']['id']);
        $this->assertNull(DB::table('users')->where('id', $id)->value('purge_at'));
    }

    public function testDeletedIdentityMustRegisterAgainWithNewUuid(): void
    {
        $first = $this->registerVia();
        $this->account->delete($first['user']['id'], $this->sidOf($first), $this->reauthTicket($first, 'wechat', 'alice', TicketStore::ACTION_DELETE));
        $this->expireDeletionPeriod();

        $afterDeletion = $this->loginVia();
        $this->assertArrayHasKey('registration_ticket', $afterDeletion, '注销后同一外部身份不能直接登录');
        $this->assertSame(0, self::rowCount('users'));

        $config = IdentityTestApp::config();
        $reborn = $this->auth->register($afterDeletion['registration_ticket'], $config['terms_version'], $config['privacy_version'])['data'];
        $this->assertNotSame($first['user']['id'], $reborn['user']['id'], '重新注册得到新的 UUID');
        $this->assertSame(1, self::rowCount('users'));
    }

    /**
     * 普通注销在删除事务内复核会话：票据消费与拿锁之间会话被吊销 / 全端退出且先提交时，
     * 返回现有 401 TOKEN_REVOKED 语义，用户 / 会话 / 绑定不被删除，不发注销事件。
     * 封禁票据入口没有会话，不适用此复核（见 BannedDeletionTest 的既有回归）。
     *
     * @throws JsonException
     */
    #[DataProvider('sessionEndMethods')]
    public function testDeleteIsRejectedWhenSessionEndsBeforeDeletionLocks(string $method): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $sid = $this->sidOf($session);
        $ticket = $this->reauthTicket($session, 'wechat', 'alice', TicketStore::ACTION_DELETE);
        DB::table('personas')->insert([
            'id' => '019a0000-0000-7000-8000-0000000000b1', 'user_id' => $userId, 'alias_name' => '分身', 'created_at' => '2026-12-01 00:00:00+00',
        ]);

        $deletedEvents = [];
        $listenerId = Event::on('identity.user_deleted', static function (array $payload) use (&$deletedEvents): void {
            $deletedEvents[] = $payload;
        });
        try {
            // 「并发退出先提交」：吊销发生在注销事务拿锁之前
            $this->tokens->{$method}($userId, $sid);

            $this->assertBusinessError(
                fn () => $this->account->delete($userId, $sid, $ticket),
                ErrorCode::TOKEN_REVOKED, 401, '会话先失效时注销必须按现有 401 语义拒绝',
            );
        } finally {
            Event::off('identity.user_deleted', $listenerId);
        }

        foreach (['users', 'personas', 'user_refresh_tokens', 'user_social_identities'] as $table) {
            $this->assertSame(1, self::rowCount($table), "$table 不得被失败注销删除");
        }
        $this->assertSame([], $deletedEvents, '失败注销不发 identity.user_deleted');
        $this->assertNotNull(DB::table('users')->where('id', $userId)->first(), '账号仍在，可用其他会话继续登录');
    }

    /** @throws JsonException */
    public function testDeleteIsRejectedWhenAccountBannedBeforeDeletionLocks(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $sid = $this->sidOf($session);
        $ticket = $this->reauthTicket($session, 'wechat', 'alice', TicketStore::ACTION_DELETE);

        // 「并发封禁先提交」：与 bind 相同的复核顺序，封禁先于删除事务拿到 users 行锁
        $this->ban($userId);

        $deletedEvents = [];
        $listenerId = Event::on('identity.user_deleted', static function (array $payload) use (&$deletedEvents): void {
            $deletedEvents[] = $payload;
        });
        try {
            $this->assertBusinessError(
                fn () => $this->account->delete($userId, $sid, $ticket),
                ErrorCode::ACCOUNT_BANNED, 403, '账号先被封禁时普通注销不能执行删除',
            );
        } finally {
            Event::off('identity.user_deleted', $listenerId);
        }

        $this->assertSame(1, self::rowCount('users'), '封禁复核失败时账号不得被删除');
        $this->assertSame(1, self::rowCount('user_refresh_tokens'), '会话不得被失败注销删除');
        $this->assertSame([], $deletedEvents, '失败注销不发 identity.user_deleted');
    }

    /** @throws JsonException */
    public function testDeleteWithSessionOnAlreadyGoneAccountReturns401(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $sid = $this->sidOf($session);
        $ticket = $this->reauthTicket($session, 'wechat', 'alice', TicketStore::ACTION_DELETE);

        // 极端并发：注销事务拿锁之前账号已被其他入口删除（会话随级联消失）
        DB::table('users')->where('id', $userId)->delete();

        $this->assertBusinessError(
            fn () => $this->account->delete($userId, $sid, $ticket),
            ErrorCode::TOKEN_REVOKED, 401, '普通入口发现账号已不存在时按 401 语义拒绝（区别于封禁票据入口的幂等返回）',
        );
        $this->assertSame(0, self::rowCount('users'));
    }

    /** @throws JsonException */
    private function bindChallenge(string $userId, string $sessionId, string $provider): string
    {
        return $this->auth->createChallenge($provider, TicketStore::PURPOSE_BIND, $userId, $sessionId)['challenge'];
    }

    /** @throws RandomException */
    private static function randomNonce(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
