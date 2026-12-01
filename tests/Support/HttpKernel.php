<?php

namespace tests\Support;

use app\bootstrap\Database;
use app\Modules\Identity\Service\TokenService;
use Monolog\Logger;
use support\App;
use support\Log;
use support\Request;
use Webman\Config;
use Webman\Middleware;
use Webman\Route;
use Workerman\Protocols\Http\Response;

/**
 * 进程内的真实 HTTP 边界：加载真实的 config/ 与路由，用 app\process\Http::onMessage 分发请求
 * （路由 → 中间件 → 控制器 → 异常处理 → 响应），不启动 Worker。
 *
 * 请求对象的复用逻辑照搬 Workerman\Connection\TcpConnection::baseRead：处理完的请求对象会被
 * destroy() 后缓存成模板，报文相同的下一个请求直接拿到它。只有这样才测得出跨请求的状态残留。
 *
 * 配置仍然来自真实的 config/*.php，只是把连接参数、密钥等通过环境变量指向隔离的测试库 / 测试 Redis。
 */
final class HttpKernel
{
    /** 测试用 JWT 密钥（与 IdentityTestApp::config() 一致，至少 32 字节） */
    public const JWT_SECRET = 'identity-test-secret-not-for-production-32b';

    private static ?self $instance = null;

    /** @var array<string, Request> 与 baseRead 一致的请求模板缓存，键为原始报文 */
    private array $templates = [];

    private FakeConnection $connection;

    private \app\process\Http $kernel;

    private function __construct()
    {
        if (IdentityTestApp::database() === null || IdentityTestApp::redisConfig() === null) {
            throw new \RuntimeException('HTTP 内核需要 IDENTITY_TEST_DB_* 与 IDENTITY_TEST_REDIS_* 环境变量');
        }

        $database = IdentityTestApp::database();
        $redis = IdentityTestApp::redisConfig();
        // 与 Worker 的 support/bootstrap.php 相同的引导顺序：配置 → 全局中间件 → bootstrap → 路由
        self::setEnv([
            'APP_DEBUG' => 'false',
            'APP_ENV' => 'testing',
            'DB_HOST' => $database['host'],
            'DB_PORT' => (string) $database['port'],
            'DB_DATABASE' => $database['database'],
            'DB_USERNAME' => $database['username'],
            'DB_PASSWORD' => $database['password'],
            'REDIS_HOST' => $redis['host'],
            'REDIS_PORT' => (string) $redis['port'],
            'REDIS_PASSWORD' => (string) ($redis['password'] ?? ''),
            // phpunit.xml 把 REDIS_DB 固定为 15；这里必须与 IdentityTestApp 用同一个库，票据才能互通
            'REDIS_DB' => (string) $redis['database'],
            'JWT_ACCESS_SECRET' => self::JWT_SECRET,
            // 平台只打开开关、不发起上游调用：挑战签发与路由校验都走真实配置
            'IDENTITY_WECHAT_ENABLED' => 'true',
            'WECHAT_APP_ID' => 'wx-http-test-appid',
            'WECHAT_APP_SECRET' => 'http-test-not-a-real-secret',
            'IDENTITY_QQ_ENABLED' => 'true',
            'QQ_APP_ID' => '101234567',
            'IDENTITY_TRUSTED_PROXIES' => '203.0.113.99',
            'IDENTITY_RL_CHALLENGE_LIMIT' => '3',
        ]);

        InterceptLogs::default();
        date_default_timezone_set('Asia/Shanghai');

        Config::clear();
        App::loadAllConfig(['route']);
        // Worker 的 support/bootstrap.php 会先 include 这些文件：项目自己的 support\Request 不走 Composer 自动加载
        foreach (config('autoload.files', []) as $file) {
            include_once $file;
        }
        Middleware::load(config('middleware', []));
        foreach (config('bootstrap', []) as $bootstrap) {
            /** @var \Webman\Bootstrap $bootstrap */
            $bootstrap::start(null);
        }
        Route::load([config_path()]);

        $this->kernel = new \app\process\Http(Request::class, Log::channel('default'), app_path(), public_path());
    }

    public static function boot(): self
    {
        return self::$instance ??= new self();
    }

    /** 运行时配置装配出的 TokenService，用它签发的 Access Token 才能通过真实的 AuthMiddleware */
    public static function tokens(): TokenService
    {
        return TokenService::fromConfig(config('identity.jwt'));
    }

    /**
     * 发送一次请求。$options：json（数组，编码为请求体）、rawBody（原始请求体）、contentType、token（Bearer）、
     * headers（追加 / 覆盖的头，值为 null 表示去掉默认头）、remoteIp（TCP 对端 IP）。
     */
    public function request(string $method, string $path, array $options = []): HttpResponse
    {
        $raw = self::rawRequest($method, $path, $options);
        $this->connection = new FakeConnection($options['remoteIp'] ?? '203.0.113.10');

        if (isset($this->templates[$raw])) {
            $request = $this->templates[$raw];
            $request->connection = $this->connection;
        } else {
            $request = new Request($raw);
            $request->connection = $this->connection;
        }

        // 与 Worker 的 support/bootstrap.php 一致：分发期间的 PHP 警告按异常处理，暴露生产环境里会变成 500 的问题
        set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0): bool {
            if (error_reporting() & $level) {
                throw new \ErrorException($message, 0, $level, $file, $line);
            }
            return true;
        });
        try {
            $this->kernel->onMessage($this->connection, $request);
        } finally {
            restore_error_handler();
        }

        // baseRead：处理完的请求对象 clone + destroy() 后成为下一次相同报文的模板
        $template = clone $request;
        $template->destroy();
        $this->templates[$raw] = $template;

        return new HttpResponse($this->connection->last ?? new Response(500, [], 'no response'));
    }

    private static function rawRequest(string $method, string $path, array $options): string
    {
        $body = array_key_exists('rawBody', $options) ? (string) $options['rawBody'] : '';
        $headers = [
            'Host' => 'fogport.test',
            'Content-Type' => $options['contentType'] ?? 'application/json',
            'Content-Length' => (string) strlen($body),
        ];
        if (array_key_exists('json', $options)) {
            $body = json_encode($options['json'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $headers['Content-Length'] = (string) strlen($body);
        }
        if (isset($options['token'])) {
            $headers['Authorization'] = 'Bearer ' . $options['token'];
        }
        foreach ($options['headers'] ?? [] as $name => $value) {
            if ($value === null) {
                unset($headers[$name]);
            } else {
                $headers[$name] = $value;
            }
        }

        $lines = [strtoupper($method) . ' ' . $path . ' HTTP/1.1'];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        return implode("\r\n", $lines) . "\r\n\r\n" . $body;
    }

    /** 同时写入 getenv / $_ENV / $_SERVER，保证 Illuminate env() 一定读到测试值 */
    private static function setEnv(array $variables): void
    {
        foreach ($variables as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }
}
