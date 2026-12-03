<?php

declare(strict_types=1);

namespace tests\Feature\Realtime;

use app\Modules\Identity\Service\TicketStore;
use app\support\Realtime\RealtimePusher;
use Illuminate\Support\Facades\DB;
use stdClass;
use tests\Feature\Identity\IdentityTestCase;
use tests\Support\HttpKernel;
use tests\Support\InterceptLogs;

final class RealtimePusherTest extends IdentityTestCase
{
    private string $directory;
    /** @var resource|null */
    private $server = null;
    /** @var resource|null */
    private $serverLog = null;

    protected function setUp(): void
    {
        parent::setUp();
        HttpKernel::boot();

        $this->directory = sys_get_temp_dir() . '/fogport-push-test-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory, 0700));
        $this->server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:0', __DIR__ . '/fixtures/push-api.php'],
            [1 => ['file', "$this->directory/log", 'a'], 2 => ['pipe', 'w']],
            $pipes,
            env_vars: ['FOGPORT_TEST_PUSH_DIRECTORY' => $this->directory] + getenv(),
        );
        self::assertIsResource($this->server);
        $this->serverLog = $pipes[2];
        stream_set_timeout($this->serverLog, 5);
        $startup = fgets($this->serverLog) ?: '';
        self::assertSame(1, preg_match('~http://127\.0\.0\.1:[0-9]+~', $startup, $match), $startup);
        HttpKernel::configurePush(['PUSH_API_LISTEN' => $match[0]]);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            fclose($this->serverLog);
            proc_close($this->server);
        }
        if (isset($this->directory)) {
            foreach (glob("$this->directory/*") as $file) {
                unlink($file);
            }
            rmdir($this->directory);
            HttpKernel::configurePush();
        }
        parent::tearDown();
    }

    public function testPublishIsAcceptedWithoutOnlineQueryAndEncodesEmptyDataAsObject(): void
    {
        // 无发送前在线查询：无订阅者频道同样被回环 API 接受（true = 发布接受，不承诺在线送达），
        // 离线判定由调用方按业务语义处理
        $pusher = new RealtimePusher();
        self::assertTrue($pusher->pushToUser('offline', 'MSG_NEW', []));
        self::assertCount(1, $this->events());

        $before = time();
        self::assertTrue($pusher->pushToUser('user-1', 'MSG_NEW', ['seq' => 42]));
        self::assertTrue($pusher->pushToUser('user-1', 'MSG_NEW', []));
        [$offline, $first, $second] = $this->events();
        $this->assertEvent($offline, 'offline', 'MSG_NEW', []);
        $this->assertEvent($first, 'user-1', 'MSG_NEW', ['seq' => 42]);
        $this->assertEvent($second, 'user-1', 'MSG_NEW', []);
        self::assertInstanceOf(stdClass::class, json_decode($second['data'])->data);
        self::assertGreaterThanOrEqual($before, json_decode($first['data'])->ts);
    }

    public function testLogoutBanAndDeletionPublishKickedAfterCommit(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $sid = $this->sidOf($session);
        $response = HttpKernel::boot()->request('POST', '/v1/auth/logout', ['token' => $session['access_token']]);
        self::assertSame(200, $response->status(), $response->rawBody());
        $this->assertEvent($this->events()[0], $userId, 'KICKED', ['sid' => $sid, 'reason' => 'session_revoked']);

        DB::beginTransaction();
        try {
            $this->facade->banUser($userId, 'test');
            self::assertCount(1, $this->events());
            DB::rollBack();
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        self::assertCount(1, $this->events());

        DB::transaction(function () use ($userId): void {
            $this->facade->banUser($userId, 'test');
            self::assertCount(1, $this->events());
        });
        $this->assertEvent($this->events()[1], $userId, 'KICKED', ['sid' => null, 'reason' => 'account_banned']);

        $this->account->confirmDeletion($this->tickets->issue(TicketStore::KIND_DELETION, ['user_id' => $userId]));
        self::assertCount(3, $this->events());
        $this->assertEvent($this->events()[2], $userId, 'KICKED', ['sid' => null, 'reason' => 'account_deleted']);
    }

    public function testFailedPublishLeavesLogoutCommittedAndLogsWarning(): void
    {
        $session = $this->registerVia();
        touch("$this->directory/fail");
        $logs = InterceptLogs::default();
        $logs->clear();

        $response = HttpKernel::boot()->request('POST', '/v1/auth/logout-all', ['token' => $session['access_token']]);
        self::assertSame(200, $response->status(), $response->rawBody());
        self::assertTrue($logs->hasWarningThatContains('实时踢线发布失败'));
        self::assertSame(0, DB::table('user_refresh_tokens')->whereNull('revoked_at')->count());
        self::assertSame([], $this->events());
    }

    public function testDisabledOrUnconfiguredPushReturnsFalse(): void
    {
        $pusher = new RealtimePusher();
        foreach ([['WS_ENABLED' => 'false'], ['PUSH_APP_SECRET' => ''], ['PUSH_APP_KEY' => '']] as $overrides) {
            HttpKernel::configurePush($overrides);
            self::assertFalse($pusher->pushToUser('user-1', 'MSG_NEW', []));
        }
        self::assertSame([], $this->events());
    }

    private function events(): array
    {
        $file = "$this->directory/events";
        return is_file($file)
            ? array_map(static fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($file, FILE_IGNORE_NEW_LINES))
            : [];
    }

    private function assertEvent(array $request, string $userId, string $type, array $data): void
    {
        self::assertSame(["private-user-$userId"], $request['channels']);
        self::assertSame($type, $request['name']);
        $frame = json_decode($request['data'], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsInt($frame['ts']);
        self::assertSame(['type' => $type, 'ts' => $frame['ts'], 'data' => $data], $frame);
    }
}
