<?php

namespace tests\Unit\Queue;

use app\queue\redis\fast\PushConsumer;
use app\queue\redis\slow\CleanupConsumer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use InvalidArgumentException;

final class ConsumerPayloadTest extends TestCase
{
    #[DataProvider('consumers')]
    public function testInvalidJobRejected(string $consumerClass): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new $consumerClass())->consume(['id' => 'test-message']);
    }

    public static function consumers(): iterable
    {
        yield 'push' => [PushConsumer::class];
        yield 'cleanup' => [CleanupConsumer::class];
    }
}
