<?php

namespace app\middleware;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Identity\Service\TokenService;
use support\Container;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 登录态校验：解析 Bearer Access Token，回表确认会话仍有效且账号未被封禁，再把登录态写进请求的 context。
 *
 * 中间件实例在进程内复用，只允许持有与请求无关的不可变依赖；
 * 登录态只存在于请求对象上，严禁转到静态属性或中间件属性（PROJECT_SPEC.md 1.2 红线 2）。
 */
class AuthMiddleware implements MiddlewareInterface
{
    private ?TokenService $tokens = null;

    /**
     * @param bool $optional true 时只在携带有效 Token 的情况下写入登录态（无效 Token 按匿名处理），
     *                       供匿名与已登录都可访问的入口使用；Token 的具体用途由 Service 按接口判断
     */
    public function __construct(private readonly bool $optional = false)
    {
    }

    public function process(Request $request, callable $handler): Response
    {
        // 接口签名限定为框架 Request；app.request_class 配置保证了运行时对象是 support\Request
        /** @var \support\Request $request */
        // 请求对象可能来自 Workerman 的请求缓存：无论走哪条分支，都先清掉可能残留的登录态再重新解析
        $request->clearIdentity();

        $authorization = $request->header('authorization');
        if (is_string($authorization) && preg_match('/^Bearer\s+(\S+)$/i', $authorization, $match)) {
            try {
                [$userId, $sessionId] = $this->tokens()->authenticate($match[1]);
                $request->setIdentity($userId, $sessionId);
            } catch (BusinessException $e) {
                if (!$this->optional) {
                    throw $e;
                }
            }
        } elseif (!$this->optional) {
            throw new BusinessException(ErrorCode::UNAUTHORIZED, '', 401);
        }

        return $handler($request);
    }

    /** 延迟到第一次请求再装配：走容器单例（config/container.php），配置缺失只会让鉴权接口失败，不会让路由加载阶段整个进程起不来 */
    private function tokens(): TokenService
    {
        return $this->tokens ??= Container::get(TokenService::class);
    }
}
