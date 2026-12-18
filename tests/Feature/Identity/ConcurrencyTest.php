<?php

namespace tests\Feature\Identity;

use JsonException;
use app\exception\ErrorCode;
use app\Modules\Identity\Service\TicketStore;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 多进程并发：同一个旧 Refresh Token、同一个第三方身份、同一个挑战，被多个真正并行的进程同时使用。
 * 每个进程独立连接 PostgreSQL / Redis，全部等到同一时刻再动手。
 */
final class ConcurrencyTest extends IdentityTestCase
{
    private const int WORKERS = 8;

    /** @throws JsonException */
    public function testConcurrentRefreshWithSameTokenSucceedsExactlyOnce(): void
    {
        $session = $this->registerVia();

        $results = $this->runInParallel(array_fill(0, self::WORKERS, ['action' => 'refresh', 'refresh_token' => $session['refresh_token']]));

        $winners = $this->assertExactlyOneSucceeded($results, ErrorCode::TOKEN_REVOKED);
        // 赢家拿到的新 Refresh Token 可用，旧的已死，且库里仍然只有一个会话
        $renewed = $this->tokens->refresh($winners[0]['result']['refresh_token']);
        $this->assertSame($this->sidOf($session), $this->tokens->parseAccessToken($renewed->accessToken)[1]);
        $this->assertBusinessError(fn () => $this->tokens->refresh($session['refresh_token']), ErrorCode::TOKEN_REVOKED, 401);
        $this->assertSame(1, self::rowCount('user_refresh_tokens'));
    }

    /** @throws JsonException */
    public function testConcurrentRegistrationOfSameIdentityCreatesExactlyOneUser(): void
    {
        // 两张注册票据指向同一个第三方身份（登录与注册之间另一端也完成了登录）
        $tickets = [
            $this->loginVia()['registration_ticket'],
            $this->loginVia()['registration_ticket'],
        ];

        $results = $this->runInParallel([
            ['action' => 'register', 'ticket' => $tickets[0]],
            ['action' => 'register', 'ticket' => $tickets[1]],
        ]);

        foreach ($results as $result) {
            $this->assertArrayNotHasKey('error', $result, '并发注册同一身份的两端都必须成功（一端新建、一端复用），不能是未预期异常：' . json_encode($result));
            $this->assertTrue($result['ok']);
        }
        $this->assertCount(1, array_filter($results, fn (array $result): bool => $result['result']['created']), '恰好一端新建账号');
        $this->assertSame($results[0]['result']['data']['user']['id'], $results[1]['result']['data']['user']['id'], '另一端复用了同一个账号');
        $this->assertSame(1, self::rowCount('users'), '并发注册不得造出两个用户');
        $this->assertSame(1, self::rowCount('user_social_identities'));
        $this->assertSame(2, self::rowCount('user_refresh_tokens'), '两次成功注册各有一个会话，落败的新建事务整体回滚');
    }

    public static function attemptsToClaimDeletedIdentity(): array
    {
        return ['旧票据注册' => ['register', 0], '绑定到另一个账号' => ['bind', 1]];
    }

    #[DataProvider('attemptsToClaimDeletedIdentity')]
    public function testClaimCannotBypassMarkerWhenBindingInsertWaitsForBannedDeletion(string $action, int $expectedUsers): void
    {
        $oldTicket = $this->loginVia()['registration_ticket'];
        $bannedUserId = $this->registerVia()['user']['id'];
        $this->ban($bannedUserId); // 模拟尚未登记封禁标记的存量账号。
        $challenge = $this->auth->createChallenge('wechat', TicketStore::PURPOSE_DELETE, null, null)['challenge'];
        $deletion = $this->auth->requestDeletion('wechat', $challenge, 'alice');

        if ($action === 'register') {
            $job = ['action' => 'register', 'ticket' => $oldTicket];
        } else {
            $other = $this->registerVia('qq', 'bob');
            $otherId = $other['user']['id'];
            $sid = $this->sidOf($other);
            $job = [
                'action' => 'bind',
                'user_id' => $otherId,
                'sid' => $sid,
                'reauth' => $this->reauthTicket($other, 'qq', 'bob'),
                'challenge' => $this->auth->createChallenge('wechat', TicketStore::PURPOSE_BIND, $otherId, $sid)['challenge'],
            ];
        }

        DB::beginTransaction();
        try {
            $this->account->confirmDeletion($deletion['deletion_ticket']);
            $this->expireDeletionPeriod();
            $results = $this->runInParallel([$job], function (): void {
                // 子进程已通过第一次检查，只有命中原绑定的唯一索引才会被注销事务阻塞。
                $deadline = microtime(true) + 8;
                do {
                    DB::select('SELECT pg_stat_clear_snapshot()');
                    /** @noinspection SqlNoDataSourceInspection PostgreSQL 由 docker compose 提供，IDE 侧不配置数据源。 */
                    $blocked = DB::scalar("SELECT EXISTS (
                        SELECT 1 FROM pg_stat_activity
                        WHERE query LIKE 'insert into %user_social_identities%'
                          AND pg_backend_pid() = ANY(pg_blocking_pids(pid))
                    )");
                    if ($blocked) {
                        break;
                    }
                    usleep(20000);
                } while (microtime(true) < $deadline);

                DB::commit();
                $this->assertTrue($blocked, '子进程必须确实等在原绑定的唯一索引上');
            });
        } finally {
            if (DB::connection()->transactionLevel() > 0) {
                DB::rollBack();
            }
        }

        $this->assertSame([['ok' => false, 'code' => ErrorCode::ACCOUNT_BANNED]], $results);
        $this->assertSame($expectedUsers, self::rowCount('users'));
        $this->assertSame($expectedUsers, self::rowCount('user_social_identities'));
        $this->assertSame($expectedUsers, self::rowCount('user_refresh_tokens'));
        $this->assertSame(1, self::rowCount('banned_identity_markers'));
    }

    /** @throws JsonException */
    public function testConcurrentConsumptionOfOneChallengeSucceedsExactlyOnce(): void
    {
        $challenge = $this->auth->createChallenge('wechat', TicketStore::PURPOSE_LOGIN, null, null)['challenge'];

        $results = $this->runInParallel(array_fill(0, self::WORKERS, ['action' => 'consume', 'challenge' => $challenge]));

        $this->assertExactlyOneSucceeded($results, ErrorCode::SOCIAL_CHALLENGE_INVALID);
    }

    /**
     * @return array 每个工作进程的输出
     *
     * @throws JsonException
     */
    private function runInParallel(array $jobs, ?callable $afterStart = null): array
    {
        $worker = __DIR__ . '/fixtures/concurrency-worker.php';
        $environment = getenv();
        $environment['IDENTITY_WORKER_START_AT'] = sprintf('%.6F', microtime(true) + 1.5);

        $processes = [];
        foreach ($jobs as $job) {
            $environment['IDENTITY_WORKER_INPUT'] = json_encode($job, JSON_THROW_ON_ERROR);
            $processes[] = [proc_open(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($worker), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 4), $environment), $pipes];
        }

        if ($afterStart !== null) {
            $afterStart();
        }

        $results = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "工作进程异常退出：$stderr");
            $results[] = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        }

        return $results;
    }

    /** 断言恰好一个进程成功，其余都以指定的业务错误码失败（不能是 500），返回成功者的输出 */
    private function assertExactlyOneSucceeded(array $results, int $expectedFailureCode): array
    {
        $succeeded = array_values(array_filter($results, fn (array $result): bool => $result['ok']));
        $failed = array_values(array_filter($results, fn (array $result): bool => !$result['ok']));

        $this->assertCount(1, $succeeded, '必须恰好一个进程成功：' . json_encode($results));
        $this->assertNotEmpty($failed, '其余进程必须失败');
        foreach ($failed as $result) {
            $this->assertArrayNotHasKey('error', $result, '失败必须是业务错误而不是未预期异常：' . json_encode($result));
            $this->assertSame($expectedFailureCode, $result['code'], json_encode($result));
        }

        return $succeeded;
    }
}
