<?php

declare(strict_types=1);

namespace tests\Unit\Identity;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Identity\Service\TicketStore;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use JsonException;
use PHPUnit\Framework\TestCase;

final class TicketStoreTest extends TestCase
{
    /** @throws JsonException */
    public function testRedisProviderIsResolvedLazilyPerIssueAndConsumeCall(): void
    {
        $calls = 0;
        $first = $this->createMock(PhpRedisConnection::class);
        $second = $this->createMock(PhpRedisConnection::class);
        $connections = [$first, $second];

        $store = new TicketStore(static function () use (&$calls, &$connections): Connection {
            return $connections[$calls++];
        }, 300);

        $this->assertSame(0, $calls, '构造 TicketStore 不得预先获取 Redis 连接');

        try {
            $store->consume(TicketStore::KIND_REGISTER, 'not-a-valid-nonce');
            $this->fail('非法 nonce 必须被拦截');
        } catch (BusinessException $e) {
            $this->assertSame(ErrorCode::SOCIAL_TICKET_INVALID, $e->getCode());
        }
        $this->assertSame(0, $calls, '格式非法时不得触发 Redis 连接');

        $storedKey = null;
        $storedPayload = null;
        $first->expects($this->once())->method('command')
            ->willReturnCallback(function (string $command, array $arguments) use (&$storedKey, &$storedPayload): string {
                $this->assertSame('setex', $command);
                [$storedKey, $ttl, $storedPayload] = $arguments;
                $this->assertSame(300, $ttl);

                return 'OK';
            });
        $nonce = $store->issue(TicketStore::KIND_REGISTER, ['provider' => 'wechat']);
        $this->assertSame(1, $calls, 'issue() 现场从 provider 取一次连接');

        $second->expects($this->once())->method('eval')
            ->willReturnCallback(function (string $lua, int $numKeys, string ...$arguments) use (&$storedKey, &$storedPayload): string {
                $this->assertSame(1, $numKeys);
                $this->assertSame([$storedKey, 'provider', 'wechat'], $arguments);

                return (string) $storedPayload;
            });
        $payload = $store->consume(TicketStore::KIND_REGISTER, $nonce, ['provider' => 'wechat']);
        $this->assertSame(['provider' => 'wechat'], $payload);
        $this->assertSame(2, $calls, 'consume() 重新经 provider 取当前连接，不缓存首次连接');
    }
}
