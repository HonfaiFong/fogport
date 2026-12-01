<?php

namespace tests\Unit\Identity;

use app\exception\Handler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use support\exception\PageNotFoundException;
use tests\Support\InterceptLogs;

/**
 * 生产兜底错误：未预期异常在 debug 关闭时不向客户端暴露底层信息；无匹配路由按统一信封输出 404。
 */
final class ErrorMaskingTest extends TestCase
{
    private string|false $originalDebug;

    public static function setUpBeforeClass(): void
    {
        // 项目自己的 support\Request 不走 Composer 自动加载，这里显式加载，避免先加载到框架的同名类
        require_once dirname(__DIR__, 3) . '/support/Request.php';
    }

    protected function setUp(): void
    {
        InterceptLogs::default();
        $this->originalDebug = getenv('APP_DEBUG');
    }

    protected function tearDown(): void
    {
        // 还原进程环境里的 APP_DEBUG，避免影响其他测试
        if ($this->originalDebug === false) {
            putenv('APP_DEBUG');
            unset($_ENV['APP_DEBUG'], $_SERVER['APP_DEBUG']);
        } else {
            putenv('APP_DEBUG=' . $this->originalDebug);
            $_ENV['APP_DEBUG'] = $_SERVER['APP_DEBUG'] = $this->originalDebug;
        }
    }

    #[DataProvider('debugValues')]
    public function testDebugFlagComesFromAppDebugAndDefaultsToOff(?string $value, bool $expected): void
    {
        if ($value === null) {
            putenv('APP_DEBUG');
            unset($_ENV['APP_DEBUG'], $_SERVER['APP_DEBUG']);
        } else {
            putenv("APP_DEBUG=$value");
            $_ENV['APP_DEBUG'] = $_SERVER['APP_DEBUG'] = $value;
        }

        $config = require dirname(__DIR__, 3) . '/config/app.php';

        $this->assertSame($expected, $config['debug'], 'APP_DEBUG=' . var_export($value, true));
    }

    public static function debugValues(): array
    {
        return [
            '未设置' => [null, false],
            '空字符串' => ['', false],
            'false' => ['false', false],
            '0' => ['0', false],
            '随便写' => ['sure', false],
            'true' => ['true', true],
            '1' => ['1', true],
        ];
    }

    public function testUnexpectedErrorsAreMaskedUnlessDebugIsOn(): void
    {
        $request = $this->request('trace-12345678');
        $failure = new RuntimeException('SQLSTATE[23502]: null value in column "openid" of relation "user_social_identities"');

        $masked = (new Handler(new NullLogger(), false))->render($request, $failure);
        $body = json_decode((string) $masked->rawBody(), true);
        $this->assertSame(500, $masked->getStatusCode());
        $this->assertSame(10006, $body['code']);
        $this->assertSame('服务器内部错误，请稍后重试', $body['message']);
        $this->assertStringNotContainsString('SQLSTATE', (string) $masked->rawBody());
        $this->assertSame('trace-12345678', $body['trace_id'], 'trace_id 仍然返回');
        $this->assertStringContainsString('SQLSTATE', json_encode(InterceptLogs::default()->getRecords()), '完整异常只进日志');

        $verbose = (new Handler(new NullLogger(), true))->render($request, $failure);
        $this->assertStringContainsString('SQLSTATE', (string) $verbose->rawBody(), 'debug 打开时才返回原始消息');
    }

    #[DataProvider('traceIds')]
    public function testUnknownRouteIsRenderedAsUnifiedNotFoundWithSafeTraceId(?string $incoming, bool $accepted): void
    {
        $request = $this->request(null);
        if ($incoming !== null) {
            $request->setHeader('x-trace-id', $incoming);
        }
        $response = (new Handler(new NullLogger(), false))->render($request, new PageNotFoundException());
        $body = json_decode((string) $response->rawBody(), true);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(10004, $body['code']);
        $this->assertSame($body['trace_id'], $response->getHeader('X-Trace-Id'));
        if ($accepted) {
            $this->assertSame($incoming, $body['trace_id']);
        } else {
            $this->assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $body['trace_id']);
        }
    }

    public static function traceIds(): array
    {
        return [
            '缺失' => [null, false],
            '合法最短值' => ['Tr._-123', true],
            '合法最长值' => [str_repeat('a', 64), true],
            '过短' => ['trace-1', false],
            '过长' => [str_repeat('a', 65), false],
            '包含非法字符' => ['trace/12345678', false],
            '末尾换行' => ["trace-12345678\n", false],
        ];
    }

    private function request(?string $traceId): \support\Request
    {
        $header = $traceId === null ? '' : "X-Trace-Id: $traceId\r\n";

        return new \support\Request("GET /v1/nope HTTP/1.1\r\nHost: fogport.test\r\n$header\r\n");
    }
}
