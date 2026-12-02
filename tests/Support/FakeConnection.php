<?php

namespace tests\Support;

use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Response;

/**
 * 假的 TCP 连接：Request::$connection 的类型限定为 TcpConnection，所以继承它，
 * 但不调用父类构造（不需要真实的 socket 与事件循环），只覆盖内核分发时真正用到的方法。
 */
final class FakeConnection extends TcpConnection
{
    public ?Response $last = null;

    /** @noinspection PhpMissingParentConstructorInspection 该测试替身无需真实 socket 和事件循环。 */
    public function __construct(private readonly string $remoteIp)
    {
    }

    public function getRemoteIp(): string
    {
        return $this->remoteIp;
    }

    public function send(mixed $sendBuffer, bool $raw = false): bool|null
    {
        $this->last = $sendBuffer;

        return true;
    }

    public function close(mixed $data = null, bool $raw = false): void
    {
        if ($data !== null) {
            $this->last = $data;
        }
    }
}
