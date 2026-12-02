<?php

declare(strict_types=1);

namespace tests\Unit\Realtime;

use app\support\Realtime\PushServer;
use PHPUnit\Framework\TestCase;
use Webman\Push\Api;
use Workerman\Protocols\Http\Request;

final class PushServerTest extends TestCase
{
    private const string CHANNEL = 'private-user-test';
    private const string KEY = 'push-test';
    private const string SECRET = 'push-test-secret';

    public function testRejectedSubscriptionsDoNotRevealCredentials(): void
    {
        $server = $this->server();
        $connection = $this->connection('1.42');
        $this->subscribe($server, $connection, self::CHANNEL, 'invalid');
        self::assertSame([
            'event' => 'pusher:error',
            'data' => ['code' => null, 'message' => 'Received invalid Auth'],
        ], $connection->last);
        $this->subscribe($server, $connection, 'public-news', '');
        self::assertSame('pusher:error', $connection->last['event']);
        self::assertSame([], $connection->channels);
    }

    public function testSubscriptionCountTracksDistinctConnections(): void
    {
        $server = $this->server();
        $owner = $this->connection('1.42');
        $stranger = $this->connection('1.43');
        $api = new Api('http://127.0.0.1:3232', self::KEY, self::SECRET);
        $auth = json_decode($api->socketAuth(self::CHANNEL, $owner->socketID), true)['auth'];

        $this->subscribe($server, $owner, self::CHANNEL, $auth);
        $this->subscribe($server, $owner, self::CHANNEL, $auth);
        self::assertSame('pusher_internal:subscription_succeeded', $owner->last['event']);

        $unsubscribe = json_encode(['event' => 'pusher:unsubscribe', 'data' => ['channel' => self::CHANNEL]]);
        $server->onMessage($stranger, $unsubscribe);
        self::assertSame(['occupied' => true, 'subscription_count' => 1], $this->channelInfo($server, $stranger));

        $server->onMessage($owner, $unsubscribe);
        self::assertSame(['occupied' => false, 'subscription_count' => 0], $this->channelInfo($server, $stranger));
    }

    private function server(): PushServer
    {
        return new PushServer('http://127.0.0.1:3232', [self::KEY => ['app_secret' => self::SECRET]]);
    }

    private function connection(string $socketId): object
    {
        return new class($socketId, self::KEY) {
            public int $clientNotSendPingCount = 0;
            public array $channels = [];
            public array $last;

            public function __construct(public string $socketID, public string $appKey)
            {
            }

            public function send(string $message): void
            {
                $this->last = json_decode($message, true, flags: JSON_THROW_ON_ERROR);
            }
        };
    }

    private function subscribe(PushServer $server, object $connection, string $channel, string $auth): void
    {
        $server->onMessage($connection, json_encode(['event' => 'pusher:subscribe', 'data' => ['channel' => $channel, 'auth' => $auth]]));
    }

    private function channelInfo(PushServer $server, object $connection): array
    {
        $path = '/apps/1024/channels/' . self::CHANNEL;
        $query = Api::buildAuthQueryString(self::KEY, self::SECRET, 'GET', $path, ['info' => 'subscription_count']);

        $server->onApiClientMessage($connection, new Request("GET $path?$query HTTP/1.1\r\nHost: localhost\r\n\r\n"));

        return $connection->last;
    }
}
