<?php

namespace tests\Unit\Queue;

use app\queue\redis\fast\PushConsumer;
use app\queue\redis\slow\CleanupConsumer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * 仍为占位的队列消费者必须显式抛出未实现异常，防止消息被静默吞掉。
 * ModerationConsumer 已委托 Safety 的 ModerationService，不再是占位。
 */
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
        yield 'cleanup' => [CleanupConsumer::class];
    }
}
