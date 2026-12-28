<?php

declare(strict_types=1);

use app\Modules\Chat\Service\ChatRealtimeService;
use app\Modules\Identity\Service\TicketStore;
use app\support\Realtime\PushServer;
use app\support\UuidV7;
use tests\Support\HttpKernel;
use tests\Support\IdentityTestApp;
use Workerman\Connection\AsyncTcpConnection;
use Workerman\Timer;
use Workerman\Worker;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (!IdentityTestApp::database() || (IdentityTestApp::redisConfig()['database'] ?? null) !== 15) {
    throw new RuntimeException('仅允许隔离测试环境');
}
Worker::$pidFile = '/tmp/fogport-flash-test.pid';
Worker::$logFile = '/tmp/fogport-flash-test.log';
$server = new Worker('websocket://127.0.0.1:18989');
$handler = new PushServer(HttpKernel::PUSH_API_LISTEN, [
    HttpKernel::PUSH_APP_KEY => ['app_secret' => HttpKernel::PUSH_APP_SECRET, 'channel_hook' => ''],
]);
$server->onWorkerStart = static function ($worker) use ($handler) {
    HttpKernel::boot();
    $handler->onWorkerStart($worker);
};
$server->onConnect = [$handler, 'onConnect'];
$server->onMessage = [$handler, 'onMessage'];
$server->onClose = [$handler, 'onClose'];

$consumer = new Worker();
$consumer->onWorkerStart = static function () {
    HttpKernel::boot();
    Timer::add(0.1, static function () {
        $line = IdentityTestApp::redis()->command('rpop', ['{redis-queue}-waiting' . ChatRealtimeService::QUEUE]);
        if ($line) {
            \support\Container::get(ChatRealtimeService::class)->consume(json_decode($line, true, flags: JSON_THROW_ON_ERROR)['data']);
        }
    });
};

$clients = new Worker();
$clients->onWorkerStart = static function () {
    $http = HttpKernel::boot();
    $auth = IdentityTestApp::services()['auth'];
    $joined = [];
    $synced = [];
    Timer::add(10, static function () {
        echo "FLASH_TIMEOUT\n";
        posix_kill(posix_getppid(), SIGINT);
    }, [], false);
    for ($i = 0; $i < 2; ++$i) {
        $challenge = $auth->createChallenge('wechat', TicketStore::PURPOSE_LOGIN, null, null)['challenge'];
        $ticket = $auth->socialLogin('wechat', $challenge, UuidV7::generate())['registration_ticket'];
        $session = $auth->register($ticket, '1.0', '1.0')['data'];
        $client = new AsyncTcpConnection('ws://127.0.0.1:18989/app/' . HttpKernel::PUSH_APP_KEY);
        $client->onMessage = static function ($socket, $frame) use ($http, $session, &$joined, &$synced) {
            $user = $session['user']['id'];
            $opts = ['token' => $session['access_token'], 'remoteIp' => '198.18.99.7'];
            $event = json_decode($frame, true, flags: JSON_THROW_ON_ERROR);
            if ($event['event'] === 'pusher:connection_established') {
                $socket->context->sid = json_decode($event['data'], true)['socket_id'];
                $channel = 'private-user-' . $user;
                $res = $http->request('POST', '/v1/push/auth', $opts + ['json' => [
                    'channel_name' => $channel, 'socket_id' => $socket->context->sid,
                ]]);
                $socket->send(json_encode(['event' => 'pusher:subscribe', 'data' => [
                    'channel' => $channel, 'auth' => $res->json()['auth'],
                ]]));
            } elseif ($event['event'] === 'pusher_internal:subscription_succeeded') {
                $res = $http->request('POST', '/v1/flash-match', $opts + ['json' => [
                    'client_request_id' => UuidV7::generate(), 'tag' => '倾听', 'socket_id' => $socket->context->sid,
                ]]);
                if ($res->status() !== 202) {
                    throw new RuntimeException($res->rawBody());
                }
                $joined[$user] = $res->json()['data']['request_id'];
            } elseif ($event['event'] === 'FLASH_SYNC_REQUIRED' && isset($joined[$user])) {
                $res = $http->request('GET', '/v1/flash-match/' . $joined[$user], $opts);
                $synced[$user] = $res->json()['data']['conversation_id'];
                if (count($synced) === 2 && count(array_unique($synced)) === 1 && $synced[$user]) {
                    echo "FLASH_WS_OK\n";
                    posix_kill(posix_getppid(), SIGINT);
                }
            }
        };
        $client->connect();
    }
};
Worker::runAll();
