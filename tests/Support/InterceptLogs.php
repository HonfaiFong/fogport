<?php

namespace tests\Support;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use ReflectionProperty;
use support\Log;

/**
 * 用内存 TestHandler 接管 support\Log 的 default 通道。
 *
 * 不启动 webman 内核（没有 config() 与文件日志）也能记录并断言日志内容，例如确认凭据不会进日志。
 * 同一个进程内只接管一次，之后总是返回同一个 handler。
 */
final class InterceptLogs
{
    private static ?TestHandler $handler = null;

    public static function default(): TestHandler
    {
        if (self::$handler === null) {
            self::$handler = new TestHandler();
            $property = new ReflectionProperty(Log::class, 'instance');
            $instances = $property->getValue();
            $instances['default'] = new Logger('default', [self::$handler]);
            $property->setValue(null, $instances);
        }

        return self::$handler;
    }
}
