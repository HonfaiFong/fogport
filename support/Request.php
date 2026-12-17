<?php
/**
 * This file is part of webman.
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the MIT-LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @author    walkor<walkor@workerman.net>
 * @copyright walkor<walkor@workerman.net>
 * @link      http://www.workerman.net/
 * @license   http://www.opensource.org/licenses/mit-license.php MIT License
 */

namespace support;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Class Request
 * @package support
 */
class Request extends \Webman\Http\Request
{
    /** 登录态在 $context 中的键 */
    private const string IDENTITY_KEY = 'identity';

    /** 受信代理须覆盖 X-Forwarded-For，只传一个已核实的来源地址。 */
    public function clientIp(): string
    {
        $ip = $this->getRemoteIp();
        $trustedProxies = config('app.trusted_proxies', []);
        if (is_array($trustedProxies) && $trustedProxies !== [] && IpUtils::checkIp($ip, $trustedProxies)) {
            $rawForwarded = $this->header('x-forwarded-for', '');
            $forwarded = is_string($rawForwarded) ? trim($rawForwarded) : '';
            if ($forwarded !== '' && filter_var($forwarded, FILTER_VALIDATE_IP) !== false) {
                $ip = $forwarded;
            }
        }

        if (!str_contains($ip, ':')) {
            return $ip;
        }

        // 统一 IPv6 文本形式，IPv4 映射地址与原 IPv4 共用额度；非合法 IP（如带端口/Unix 套接字）原样兜底不 500。
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return $ip;
        }
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            $packed = substr($packed, 12);
        }

        return inet_ntop($packed) ?: $ip;
    }

    /**
     * 写入当前请求的登录态（AuthMiddleware）。
     *
     * Workerman 会把处理完的请求对象 destroy() 后作为模板缓存，报文相同的下一个请求直接复用它；
     * destroy() 只清理 context / properties / connection，所以登录态必须放在 $context 里，
     * 放在声明属性上会跨请求残留。登录态也只存在于请求对象上，严禁转移到静态属性或单例中（PROJECT_SPEC.md 1.2 红线 2）。
     */
    public function setIdentity(string $userId, string $sessionId): void
    {
        $this->context[self::IDENTITY_KEY] = ['user_id' => $userId, 'sid' => $sessionId];
    }

    public function clearIdentity(): void
    {
        unset($this->context[self::IDENTITY_KEY]);
    }

    /** @return array{user_id: string, sid: string}|null */
    public function identity(): ?array
    {
        return $this->context[self::IDENTITY_KEY] ?? null;
    }

    /** 受保护路由上的登录态；路由漏挂 AuthMiddleware 时按未登录处理，而不是带着空身份继续执行 */
    public function requireIdentity(): array
    {
        return $this->identity() ?? throw new BusinessException(ErrorCode::UNAUTHORIZED, '', 401);
    }
}
