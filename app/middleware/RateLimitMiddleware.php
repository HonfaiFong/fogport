<?php

declare(strict_types=1);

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

/** 按用户限流时须放在 AuthMiddleware 之后。 */
final class RateLimitMiddleware implements MiddlewareInterface
{
    private readonly string $by;
    private readonly int $limit;
    private readonly int $window;

    public function __construct(private readonly string $scene)
    {
        $rule = config("rate_limit.$scene");
        if (!is_array($rule)
            || !isset($rule['by'], $rule['limit'], $rule['window'])
            || !in_array($rule['by'], ['ip', 'user'], true)
            || !is_int($rule['limit']) || $rule['limit'] <= 0
            || !is_int($rule['window']) || $rule['window'] <= 0
        ) {
            throw new InvalidArgumentException("无效的限流配置：$scene");
        }

        $this->by = $rule['by'];
        $this->limit = $rule['limit'];
        $this->window = $rule['window'];
    }

    /** @throws Throwable */
    public function process(Request $request, callable $handler): Response
    {
        /** @var \support\Request $request */
        $key = $this->by === 'user'
            ? 'user:' . strtolower($request->requireIdentity()['user_id'])
            : 'ip:' . $request->clientIp();

        $limiter = new RateLimiter(Redis::connection());
        if (!$limiter->allow($this->scene, $key, $this->limit, $this->window)) {
            throw new BusinessException(ErrorCode::RATE_LIMITED, '', 429);
        }

        return $handler($request);
    }
}
