<?php

namespace app\middleware;

use Throwable;
use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\support\RateLimiter;
use support\Redis;
use InvalidArgumentException;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 滑动窗口限流中间件：按客户端 IP 或按用户对指定场景计数，超限返回 429。
 *
 * 阈值取自 config("$configGroup.rate_limit.$scene")；键名前缀取 $keyNamespace，
 * 最终键为 fogport:rl:sliding:{keyNamespace}:{scene}:{key}。缺省 configGroup=identity、keyNamespace=auth，
 * 与既有 1~2 参调用 100% 向下兼容（物理键名统一切到 rl:sliding: 前缀）。受信代理始终来自
 * config('identity.rate_limit.trusted_proxies')（代理拓扑是部署级事实，不分模块）。
 * keyMode 为 user 时必须排在 AuthMiddleware 之后。实例在进程内复用，只持有不可变配置。
 */
class RateLimitMiddleware implements MiddlewareInterface
{
    private const string FORWARDED_FOR = 'x-forwarded-for';

    private readonly int $limit;
    private readonly int $window;

    /** @var string[] 受信代理列表（IP 或 CIDR） */
    private readonly array $trustedProxies;

    public function __construct(
        private readonly string $scene,
        private readonly string $keyMode = 'ip',
        private readonly string $configGroup = 'identity',
        private readonly string $keyNamespace = 'auth',
    ) {
        $limits = config("$this->configGroup.rate_limit.$scene") ?? [];
        if (!isset($limits['limit'], $limits['window'])) {
            throw new InvalidArgumentException("$this->configGroup.rate_limit.$scene 未配置");
        }
        $this->limit = (int) $limits['limit'];
        $this->window = (int) $limits['window'];
        $this->trustedProxies = array_map('strval', (array) config('identity.rate_limit.trusted_proxies', []));
    }

    /** @throws Throwable */
    public function process(Request $request, callable $handler): Response
    {
        /** @var \support\Request $request */
        $key = $this->keyMode === 'user'
            ? 'user:' . $request->requireIdentity()['user_id']
            : 'ip:' . self::clientIp($request, $this->trustedProxies);

        if (!(new RateLimiter(Redis::connection()))->allow("$this->keyNamespace:$this->scene", $key, $this->limit, $this->window)) {
            throw new BusinessException(ErrorCode::RATE_LIMITED, '', 429);
        }

        return $handler($request);
    }

    /**
     * 限流用的客户端 IP。
     *
     * 默认只用 TCP 连接的对端 IP。只有对端是显式配置的受信代理（反向代理 / 网关）时，才采信它在
     * X-Forwarded-For 末尾写入的那一个来源 IP，且必须是合法地址。不使用 Webman 的 getRealIp()：
     * 它会信任一切内网对端的转发头，而面向内网的直连客户端并不都是可信代理。
     *
     * @param string[] $trustedProxies
     */
    public static function clientIp(Request $request, array $trustedProxies): string
    {
        $remoteIp = $request->getRemoteIp();
        foreach ($trustedProxies as $proxy) {
            if (!self::ipMatches($remoteIp, trim($proxy))) {
                continue;
            }
            $forwarded = explode(',', (string) $request->header(self::FORWARDED_FOR, ''));
            $forwarded = trim((string) end($forwarded));

            return filter_var($forwarded, FILTER_VALIDATE_IP) !== false ? $forwarded : $remoteIp;
        }

        return $remoteIp;
    }

    /** 精确 IP 或 CIDR 匹配（IPv4 / IPv6） */
    private static function ipMatches(string $ip, string $pattern): bool
    {
        if ($pattern === '') {
            return false;
        }
        if (!str_contains($pattern, '/')) {
            return $pattern === $ip;
        }

        [$subnet, $bits] = explode('/', $pattern, 2);
        if (!preg_match('/\A[0-9]+\z/', $bits)) {
            return false;
        }

        $ipBinary = @inet_pton($ip);
        $subnetBinary = @inet_pton($subnet);
        if ($ipBinary === false || $subnetBinary === false || strlen($ipBinary) !== strlen($subnetBinary)) {
            return false;
        }

        $bits = (int) $bits;
        $maxBits = strlen($ipBinary) * 8;
        if ($bits > $maxBits) {
            return false;
        }
        $fullBytes = intdiv($bits, 8);
        if ($fullBytes > 0 && !str_starts_with($ipBinary, substr($subnetBinary, 0, $fullBytes))) {
            return false;
        }
        $remainingBits = $bits % 8;

        return $remainingBits === 0
            || ((ord($ipBinary[$fullBytes]) ^ ord($subnetBinary[$fullBytes])) & (0xFF << (8 - $remainingBits))) === 0;
    }
}
