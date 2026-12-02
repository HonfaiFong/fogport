<?php

namespace app\Modules\Identity\Social;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use support\Log;
use Throwable;
use Workerman\Http\Client;
use Workerman\Http\Request;
use Workerman\Http\Response;

/**
 * 基于 workerman/http-client 的上游传输实现。
 *
 * - 协程内以同步写法调用：等待上游期间让出事件循环，不阻塞 HTTP Worker（见 app\process\Http）
 * - 上游地址由各 Provider 以固定常量给出，本类不接受调用方传入的 host
 * - 官方客户端默认 verify_peer=false / allow_self_signed=true，必须显式覆盖为严格校验
 * - 不跟随重定向：微信的 query 携带 AppSecret，3xx 一律按上游错误处理
 * - 连接与读超时显式配置；超时后不重试，由客户端重新发起授权
 * - 日志只记录状态码与错误类别，不记录 URL、query、响应体与原始异常消息
 */
final class WorkermanHttpTransport implements SocialHttpTransport
{
    public const int DEFAULT_MAX_CONN_PER_ADDR = 64;

    private const array ALLOW_REDIRECTS_NONE = ['max' => 0];

    private static ?Client $sharedClient = null;
    private static array $sharedClientOptions = [];

    public function __construct(
        private readonly int $connectTimeout,
        private readonly int $timeout,
        private readonly int $maxConnectionsPerAddress = self::DEFAULT_MAX_CONN_PER_ADDR,
    ) {
    }

    /** 传给 Workerman\Http\Client 的连接池选项；独立成方法便于测试断言 TLS 校验没有被关闭 */
    public function clientOptions(): array
    {
        return [
            'connect_timeout' => $this->connectTimeout,
            'timeout' => $this->timeout,
            'max_conn_per_addr' => $this->maxConnectionsPerAddress,
            'keepalive_timeout' => 15,
            'context' => [
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                    'allow_self_signed' => false,
                ],
            ],
        ];
    }

    /** 隔离同进程内重新加载配置的测试内核。 */
    public static function resetClient(): void
    {
        self::$sharedClient = null;
        self::$sharedClientOptions = [];
    }

    private function client(): Client
    {
        $options = $this->clientOptions();
        if (self::$sharedClient === null || self::$sharedClientOptions !== $options) {
            self::$sharedClient = new class ($options) extends Client {
                public function recycleConnectionFromRequest(Request $request, ?Response $response = null): void
                {
                    // http-client 3.1.4 的 errorHandler 闭包捕获了整份请求（含 query）。
                    // 必须在归还连接前清除，归还时可能立即把连接分配给下一个等待中的请求。
                    if ($connection = $request->getConnection()) {
                        $connection->errorHandler = null;
                    }
                    parent::recycleConnectionFromRequest($request, $response);
                }
            };
            self::$sharedClientOptions = $options;
        }

        return self::$sharedClient;
    }

    public function getJson(string $url, array $query): array
    {
        try {
            $response = $this->client()->request($url, [
                'query' => $query,
                'allow_redirects' => self::ALLOW_REDIRECTS_NONE,
                'headers' => ['Accept' => 'application/json'],
            ]);
        } catch (Throwable $e) {
            Log::error('social upstream transport failed', ['error' => $this->errorCategory($e)]);
            throw new BusinessException(ErrorCode::SOCIAL_UPSTREAM_ERROR, '', 502);
        }

        // 协程之外调用时 http-client 走回调模式并返回 null，这里只支持协程内的同步写法
        if (!$response instanceof Response) {
            Log::error('social upstream transport returned no response');
            throw new BusinessException(ErrorCode::SOCIAL_UPSTREAM_ERROR, '', 502);
        }

        $status = $response->getStatusCode();
        $json = json_decode((string) $response->getBody(), true);
        if ($status !== 200 || !is_array($json) || ($json !== [] && array_is_list($json))) {
            Log::warning('social upstream unexpected response', ['status' => $status]);
            throw new BusinessException(ErrorCode::SOCIAL_UPSTREAM_ERROR, '', 502);
        }

        return $json;
    }

    private function errorCategory(Throwable $e): string
    {
        return str_contains($e->getMessage(), 'timeout') ? 'timeout' : $e::class;
    }
}
