<?php

namespace app\Modules\Identity\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use Closure;
use Illuminate\Redis\Connections\Connection;
use JsonException;

/**
 * Redis 一次性票据：第三方登录挑战（challenge）、注册票据、重新验证票据、注销票据。
 *
 * - 票据本身是 256 位随机数，同时作为键名的一部分；载荷只存在 Redis，5 分钟过期
 * - 消费是一段 Lua：读出载荷 → 逐项核对期望字段 → 删除，三步原子完成，重放必然失败
 * - 任何一项核对失败都会立即删除票据（一次性，不做二次尝试）
 * - 校验在入口完成之后才消费票据，参数错误不会白白烧掉票据
 */
final class TicketStore
{
    public const string KIND_CHALLENGE = 'challenge';
    public const string KIND_REGISTER = 'register';
    public const string KIND_REAUTH = 'reauth';
    public const string KIND_DELETION = 'deletion';

    /** 用途：匿名登录 / 登录后绑定新平台 / 重新验证已有绑定 / 被封禁账号的注销申请 */
    public const string PURPOSE_LOGIN = 'login';
    public const string PURPOSE_BIND = 'bind';
    public const string PURPOSE_REAUTH = 'reauth';
    public const string PURPOSE_DELETE = 'delete';

    /** 重新验证票据只能用于签发时声明的这一个动作 */
    public const string ACTION_BIND = 'bind';
    public const string ACTION_DELETE = 'delete';

    private const string NONCE_PATTERN = '/^[A-Za-z0-9_-]{43}$/';

    private const string KEY_PREFIX = 'auth:ticket:';

    private const string CONSUME_LUA = <<<'LUA'
        local raw = redis.call('GET', KEYS[1])
        if not raw then
            return false
        end
        local data = cjson.decode(raw)
        for i = 1, #ARGV, 2 do
            if data[ARGV[i]] ~= ARGV[i + 1] then
                redis.call('DEL', KEYS[1])
                return false
            end
        end
        redis.call('DEL', KEYS[1])
        return raw
        LUA;

    /** @param Closure(): Connection $redisProvider 延迟获取当前可用的 Redis 连接（仅在实际读写时调用） */
    public function __construct(private readonly Closure $redisProvider, private readonly int $ttl)
    {
    }

    /**
     * 签发票据，返回随机 nonce。
     *
     * @param string $kind KIND_* 常量，同时作为键空间隔离
     * @param array $payload 载荷，消费时用于逐项核对
     * @throws JsonException
     */
    public function issue(string $kind, array $payload): string
    {
        $nonce = self::randomNonce();
        $this->connection()->command('setex', [$this->key($kind, $nonce), $this->ttl, json_encode($payload, JSON_THROW_ON_ERROR)]);

        return $nonce;
    }

    /**
     * 消费一次性挑战：用途、平台必须与签发时一致；绑定 / 重新验证的挑战还必须属于当前用户与当前会话。
     *
     * @throws JsonException
     */
    public function consumeChallenge(
        string $challenge,
        string $purpose,
        string $provider,
        ?string $userId = null,
        ?string $sessionId = null,
    ): void {
        $expected = ['purpose' => $purpose, 'provider' => $provider];
        if ($userId !== null) {
            $expected['user_id'] = $userId;
            $expected['sid'] = $sessionId;
        }
        $this->consume(self::KIND_CHALLENGE, $challenge, $expected);
    }

    /**
     * 原子消费票据并返回载荷。
     *
     * @param array $expected 必须与签发时完全一致的字段（用途 / 平台 / user_id / sid 等）
     * @throws JsonException
     * @throws BusinessException 票据不存在、已过期、已被使用或字段不符（SOCIAL_CHALLENGE_INVALID / SOCIAL_TICKET_INVALID）
     */
    public function consume(string $kind, string $nonce, array $expected = []): array
    {
        // 键名由 nonce 拼接而成，格式校验是这里的安全边界，不能只依赖入口
        if (!preg_match(self::NONCE_PATTERN, $nonce)) {
            throw self::invalid($kind);
        }

        // KEYS[1] 之后依次是期望字段的键值对（Illuminate Connection::eval 为 Predis 风格签名）；
        // phpredis 会自动把 OPT_PREFIX 套到 KEYS 上，这里传裸键名即可
        $arguments = [$this->key($kind, $nonce)];
        foreach ($expected as $field => $value) {
            $arguments[] = (string) $field;
            $arguments[] = (string) $value;
        }

        /** @noinspection PhpPossiblePolymorphicInvocationInspection Webman 配置使用 PhpRedis，连接支持 eval。 */
        $raw = $this->connection()->eval(self::CONSUME_LUA, 1, ...$arguments);
        if (!is_string($raw)) {
            throw self::invalid($kind);
        }

        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    private function connection(): Connection
    {
        return ($this->redisProvider)();
    }

    private static function invalid(string $kind): BusinessException
    {
        return new BusinessException(
            $kind === self::KIND_CHALLENGE ? ErrorCode::SOCIAL_CHALLENGE_INVALID : ErrorCode::SOCIAL_TICKET_INVALID,
            '',
            400,
        );
    }

    private static function randomNonce(): string
    {
        /** @noinspection PhpUnhandledExceptionInspection 安全随机源失效应交给全局异常处理器。 */
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private function key(string $kind, string $nonce): string
    {
        return self::KEY_PREFIX . $kind . ':' . $nonce;
    }
}
