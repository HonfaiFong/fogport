<?php

namespace tests\Unit\Identity;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use support\Request;
use tests\Support\FakeConnection;
use Webman\Config;

/**
 * 限流用的客户端 IP：默认只认 TCP 对端；只有对端是显式配置的受信代理时，才采信它在 X-Forwarded-For 写入的单个合法地址。
 */
final class ClientIpTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // 项目自己的 support\Request 不走 Composer 自动加载，这里显式加载，避免先加载到框架的同名类
        require_once dirname(__DIR__, 3) . '/support/Request.php';
    }

    public static function cases(): array
    {
        return [
            '没有受信代理：只认对端 IP' => [[], '203.0.113.5', null, '203.0.113.5'],
            '没有受信代理：伪造 X-Forwarded-For 无效' => [[], '203.0.113.5', '198.51.100.9', '203.0.113.5'],
            '内网对端不等于受信代理' => [[], '10.0.0.7', '198.51.100.9', '10.0.0.7'],
            '受信代理：采信 X-Forwarded-For' => [['10.0.0.7'], '10.0.0.7', '198.51.100.9', '198.51.100.9'],
            '受信代理：多值头退回对端' => [['10.0.0.7'], '10.0.0.7', '198.51.100.9, 192.0.2.44', '10.0.0.7'],
            'IPv6 直连规范化' => [[], '2001:0db8:0:0:0:0:0:1', null, '2001:db8::1'],
            'IPv6 转发规范化' => [['10.0.0.7'], '10.0.0.7', '2001:DB8::01', '2001:db8::1'],
            '映射地址共用 IPv4 额度' => [[], '::ffff:c000:201', null, '192.0.2.1'],
            '未在受信列表的直连即使带 XFF 与自定义头仍只认对端' => [['10.0.0.7'], '203.0.113.8', '198.51.100.9', '203.0.113.8'],
            '受信代理：非法地址退回对端 IP' => [['10.0.0.7'], '10.0.0.7', 'unknown', '10.0.0.7'],
            '受信代理：带端口的值不是合法 IP' => [['10.0.0.7'], '10.0.0.7', '198.51.100.9:443', '10.0.0.7'],
            '受信代理：空头退回对端 IP' => [['10.0.0.7'], '10.0.0.7', '', '10.0.0.7'],
            '对端不在受信列表里' => [['10.0.0.8'], '10.0.0.7', '198.51.100.9', '10.0.0.7'],
            'CIDR 命中' => [['10.0.0.0/8'], '10.1.2.3', '198.51.100.9', '198.51.100.9'],
            'CIDR /25 命中' => [['10.0.0.0/25'], '10.0.0.127', '198.51.100.9', '198.51.100.9'],
            'CIDR /25 未命中' => [['10.0.0.0/25'], '10.0.0.128', '198.51.100.9', '10.0.0.128'],
            '显式十进制 /0 命中' => [['0.0.0.0/0'], '10.0.0.7', '198.51.100.9', '198.51.100.9'],
            'CIDR 缺少前缀长度' => [['10.0.0.0/'], '10.0.0.7', '198.51.100.9', '10.0.0.7'],
            'CIDR 前缀长度为文本' => [['10.0.0.0/bad'], '10.0.0.7', '198.51.100.9', '10.0.0.7'],
            'CIDR 前缀长度有后缀' => [['10.0.0.0/8bad'], '10.0.0.7', '198.51.100.9', '10.0.0.7'],
            'CIDR 前缀长度为科学计数法' => [['10.0.0.0/0e8'], '10.0.0.7', '198.51.100.9', '10.0.0.7'],
            'CIDR 前缀长度带正号' => [['10.0.0.0/+0'], '10.0.0.7', '198.51.100.9', '10.0.0.7'],
            'CIDR 前缀长度为负数' => [['10.0.0.0/-1'], '10.0.0.7', '198.51.100.9', '10.0.0.7'],
            'CIDR 前缀长度超过 IPv4 上限' => [['10.0.0.0/33'], '10.0.0.7', '198.51.100.9', '10.0.0.7'],
            'IPv6 CIDR 命中' => [['2001:db8::/32'], '2001:db8::1', '2001:db9::5', '2001:db9::5'],
            'IPv6 CIDR 未命中' => [['2001:db8::/32'], '2001:db9::1', '2001:db9::5', '2001:db9::1'],
            'CIDR 前缀长度超过 IPv6 上限' => [['2001:db8::/129'], '2001:db8::1', '2001:db9::5', '2001:db8::1'],
            'IPv4 规则不匹配 IPv6 对端' => [['10.0.0.0/8'], '2001:db8::1', '198.51.100.9', '2001:db8::1'],
            'IPv4 映射地址命中 IPv4 受信代理' => [['10.0.0.7'], '::ffff:10.0.0.7', '198.51.100.9', '198.51.100.9'],
            'IPv4 映射地址命中 IPv4 CIDR 受信代理' => [['10.0.0.0/8'], '::ffff:10.1.2.3', '198.51.100.9', '198.51.100.9'],
            '受信代理配置缺失（null）安全回退对端' => [null, '203.0.113.5', '198.51.100.9', '203.0.113.5'],
            '含冒号的非合法地址安全原样返回不崩溃' => [[], '127.0.0.1:8080', null, '127.0.0.1:8080'],
            '空的受信条目被忽略' => [[''], '10.0.0.7', '198.51.100.9', '10.0.0.7'],
        ];
    }

    #[DataProvider('cases')]
    public function testClientIp(?array $trustedProxies, string $remoteIp, ?string $forwardedFor, string $expected): void
    {
        $headers = $forwardedFor === null ? '' : "X-Forwarded-For: $forwardedFor\r\n";
        $request = new Request("GET /v1/me HTTP/1.1\r\nHost: fogport.test\r\n$headers\r\n");
        $request->connection = new FakeConnection($remoteIp);

        $cache = new ReflectionProperty(Config::class, 'flatCache');
        $original = $cache->getValue();
        try {
            $cache->setValue(null, ['app.trusted_proxies' => $trustedProxies] + $original);
            $this->assertSame($expected, $request->clientIp());
        } finally {
            $cache->setValue(null, $original);
        }
    }
}
