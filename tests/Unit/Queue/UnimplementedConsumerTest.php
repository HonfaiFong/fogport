<?php

namespace tests\Unit\Queue;

use app\queue\redis\fast\PushConsumer;
use app\queue\redis\slow\CleanupConsumer;
use app\queue\redis\slow\ModerationConsumer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class UnimplementedConsumerTest extends TestCase
{
    #[DataProvider('consumers')]
    public function testUnimplementedConsumerThrows(string $consumerClass): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Consumer not implemented: ' . $consumerClass);

        (new $consumerClass())->consume(['id' => 'test-message']);
    }

    public static function consumers(): iterable
    {
        yield 'push' => [PushConsumer::class];
        yield 'moderation' => [ModerationConsumer::class];
        yield 'cleanup' => [CleanupConsumer::class];
    }
}
