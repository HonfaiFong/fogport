<?php

namespace app\Modules\Identity\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Identity\DTO\IssuedTokens;
use app\Modules\Identity\Model\User;
use app\Modules\Identity\Model\UserPushDevice;
use app\Modules\Identity\Model\UserRefreshToken;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use UnexpectedValueException;
use Webman\Event\Event;

/**
 * 站内双 Token：Access Token（JWT，短效不入库）+ Refresh Token（随机 opaque，哈希入库）。
 *
 * - Access Token 固定 HS256 验签，携带 sub / sid / iss / aud / iat / exp
 * - Refresh Token 是 256 位随机数，库内只存 SHA-256；user_refresh_tokens.id 即 sid，一个会话一行
 * - 会话有效期自创建起固定（默认 30 天），轮换只换哈希不顺延
 * - 受保护请求每次回表确认会话仍有效，因此退出 / 封禁 / 注销后旧 Access Token 下一次请求即失效
 */
final class TokenService
{
    public const string ALGORITHM = 'HS256';

    private const string REFRESH_TOKEN_PATTERN = '/^[A-Za-z0-9_-]{43}$/';

    private readonly Key $key;

    public function __construct(
        private readonly string $secret,
        private readonly string $issuer,
        private readonly string $audience,
        private readonly int $accessTtl,
        private readonly int $refreshTtl,
    ) {
        if ($secret === '') {
            throw new InvalidArgumentException('JWT_ACCESS_SECRET 未配置，拒绝以空密钥签发 Access Token');
        }
        // 与 php-jwt 的 HS256 最小密钥长度一致：在装配时就失败，而不是等到签发时抛 DomainException
        if (strlen($secret) < 32) {
            throw new InvalidArgumentException('JWT_ACCESS_SECRET 长度不足 32 字节');
        }
        $this->key = new Key($secret, self::ALGORITHM);
    }

    /** @param array $config config('identity.jwt') */
    public static function fromConfig(array $config): self
    {
        return new self($config['secret'], $config['issuer'], $config['audience'], $config['access_ttl'], $config['refresh_ttl']);
    }

    /** 新建会话并签发双 Token */
    public function issueSession(string $userId): IssuedTokens
    {
        $refreshToken = self::randomToken();
        $sessionId = UuidV7::generate();
        $now = CarbonImmutable::now();
        $expiresAt = $now->addSeconds($this->refreshTtl);

        UserRefreshToken::query()->create([
            'id' => $sessionId,
            'user_id' => $userId,
            'token_hash' => self::hash($refreshToken),
            'expires_at' => $expiresAt,
        ]);

        return new IssuedTokens($this->issueAccessToken($userId, $sessionId), $this->accessTtl, $refreshToken, $expiresAt);
    }

    /**
     * 用 Refresh Token 换取新的双 Token。
     *
     * 全部在一个事务里完成，锁顺序固定为 users → user_refresh_tokens（与登录、绑定、注销一致）：
     * 1. 按哈希定位候选会话（不加锁）；
     * 2. 锁用户行并校验账号状态：被封禁直接拒绝，事务回滚，不留下任何写入；
     * 3. 带条件的 UPDATE 完成轮换：只有哈希仍匹配且未吊销、未过期的行才会被改写，
     *    所以同一个旧 Token 并发刷新只会有一个请求成功，其余按已失效处理。
     */
    public function refresh(string $refreshToken): IssuedTokens
    {
        if (!preg_match(self::REFRESH_TOKEN_PATTERN, $refreshToken)) {
            throw new BusinessException(ErrorCode::TOKEN_REVOKED, '', 401);
        }

        $newToken = self::randomToken();
        $now = self::dbTime(CarbonImmutable::now());

        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        [$user, $sessionId, $expiresAt] = DB::transaction(function () use ($refreshToken, $newToken, $now): array {
            $candidate = UserRefreshToken::query()
                ->where('token_hash', self::hash($refreshToken))
                ->first(['id', 'user_id', 'expires_at']);
            if ($candidate === null) {
                throw new BusinessException(ErrorCode::TOKEN_REVOKED, '', 401);
            }

            $user = User::query()->whereKey($candidate->user_id)->lockForUpdate()->first();
            if ($user === null) {
                throw new BusinessException(ErrorCode::TOKEN_REVOKED, '', 401);
            }
            $user->assertNotBanned();

            $rotated = UserRefreshToken::query()
                ->whereKey($candidate->id)
                ->where('token_hash', self::hash($refreshToken))
                ->whereNull('revoked_at')
                ->where('expires_at', '>', $now)
                ->update(['token_hash' => self::hash($newToken)]);
            if ($rotated !== 1) {
                throw new BusinessException(ErrorCode::TOKEN_REVOKED, '', 401);
            }

            return [$user, $candidate->id, CarbonImmutable::parse($candidate->expires_at)];
        });

        return new IssuedTokens($this->issueAccessToken($user->id, $sessionId), $this->accessTtl, $newToken, $expiresAt);
    }

    /**
     * 在当前事务内锁定会话行并确认它仍然有效（未吊销、未过期）。
     * 供需要在等待外部 I/O 之后再落库的流程复核「等待期间会话没有被退出 / 吊销」；
     * 必须在锁住 users 行之后调用，锁顺序 users → user_refresh_tokens。
     */
    public function lockActiveSession(string $userId, string $sessionId): void
    {
        self::lockActiveSessionForUser($userId, $sessionId);
    }

    /**
     * 在当前事务内锁定指定用户的活跃会话（未吊销、未过期）；
     * 必须在锁住 users 行之后调用，锁顺序 users → user_refresh_tokens。
     */
    public static function lockActiveSessionForUser(string $userId, string $sessionId): void
    {
        $active = UserRefreshToken::query()
            ->whereKey($sessionId)
            ->where('user_id', $userId)
            ->active(self::dbTime(CarbonImmutable::now()))
            ->lockForUpdate()
            ->first(['id']);
        if ($active === null) {
            throw new BusinessException(ErrorCode::TOKEN_REVOKED, '', 401);
        }
    }

    /** 吊销指定会话（退出登录）并同事务清理该会话绑定的推送设备，提交后才发事件 */
    public function revoke(string $userId, string $sessionId): void
    {
        $userId = strtolower($userId);
        $sessionId = strtolower($sessionId);

        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        DB::transaction(static function () use ($userId, $sessionId): void {
            // 锁顺序与 upsert / refresh 一致：user_refresh_tokens → user_push_devices
            UserRefreshToken::query()
                ->where('id', $sessionId)
                ->where('user_id', $userId)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => self::dbTime(CarbonImmutable::now())]);

            UserPushDevice::query()
                ->where('user_id', $userId)
                ->where('session_id', $sessionId)
                ->delete();

            DB::afterCommit(static fn () => Event::emit('identity.session_revoked', [
                'user_id' => $userId, 'sid' => $sessionId, 'reason' => 'session_revoked',
            ]));
        });
    }

    /** 吊销该用户的全部会话（全端退出 / 封禁）并同事务清理全部设备绑定，提交后才发事件 */
    public function revokeAll(string $userId, string $reason = 'sessions_revoked'): void
    {
        $userId = strtolower($userId);

        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        DB::transaction(static function () use ($userId, $reason): void {
            // 锁顺序与 banUser / upsert 一致：users → user_refresh_tokens → user_push_devices
            User::query()->whereKey($userId)->lockForUpdate()->first();

            UserRefreshToken::query()
                ->where('user_id', $userId)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => self::dbTime(CarbonImmutable::now())]);

            UserPushDevice::query()
                ->where('user_id', $userId)
                ->delete();

            DB::afterCommit(static fn () => Event::emit('identity.user_sessions_revoked', [
                'user_id' => $userId, 'sid' => null, 'reason' => $reason,
            ]));
        });
    }

    /** 每批独立提交，避免在整轮清理期间持有行锁。删除按主键 id 分批，替代原生 ctid 子查询。 */
    public static function pruneStaleSessions(
        int $batchSize = 1000,
        int $revokedRetentionDays = 7,
        int $expiredRetentionDays = 1,
        int $maxBatches = 50,
    ): int {
        if ($batchSize < 1 || $maxBatches < 1 || $revokedRetentionDays < 0 || $expiredRetentionDays < 0) {
            throw new InvalidArgumentException('会话清理批量与批次数必须为正数，保留天数不得为负数');
        }

        $now = CarbonImmutable::now();
        $expiredBefore = self::dbTime($now->subDays($expiredRetentionDays));
        $revokedBefore = self::dbTime($now->subDays($revokedRetentionDays));
        $deleted = 0;
        for ($batch = 0; $batch < $maxBatches; $batch++) {
            $ids = UserRefreshToken::query()
                ->where(static function ($query) use ($expiredBefore, $revokedBefore): void {
                    $query->where('expires_at', '<', $expiredBefore)
                        ->orWhere(static fn ($q) => $q->whereNotNull('revoked_at')->where('revoked_at', '<', $revokedBefore));
                })
                ->limit($batchSize)
                ->pluck('id')
                ->all();
            if ($ids === []) {
                break;
            }

            $deleted += UserRefreshToken::query()->whereIn('id', $ids)->delete();
            if (count($ids) < $batchSize) {
                break;
            }
        }

        return $deleted;
    }

    /**
     * 受保护请求的会话校验，返回 [userId, sessionId]。
     *
     * @throws BusinessException Token 无效 / 过期（401）、会话已吊销或过期（401）、账号被封禁（403）
     */
    public function authenticate(string $accessToken): array
    {
        [$userId, $sessionId] = $this->parseAccessToken($accessToken);
        self::assertActiveSession($userId, $sessionId);

        return [$userId, $sessionId];
    }

    /** 校验可信来源提供的账号与会话标识，供 HTTP 鉴权及一次性 WS 票据使用。 */
    public static function assertActiveSession(string $userId, string $sessionId): void
    {
        $token = UserRefreshToken::query()
            ->whereKey($sessionId)
            ->where('user_id', $userId)
            ->active(self::dbTime(CarbonImmutable::now()))
            ->with('user:id,status')
            ->first();
        $status = $token?->user?->status;

        if ($status === null) {
            throw new BusinessException(ErrorCode::TOKEN_REVOKED, '', 401);
        }
        if ((int) $status === User::STATUS_BANNED) {
            throw new BusinessException(ErrorCode::ACCOUNT_BANNED, '', 403);
        }
    }

    /**
     * 校验 Access Token 的签名、算法与有效期，并核对签发方；返回 [sub, sid]。
     */
    public function parseAccessToken(string $token): array
    {
        try {
            $claims = JWT::decode($token, $this->key);
        } catch (ExpiredException) {
            throw new BusinessException(ErrorCode::TOKEN_EXPIRED, '', 401);
        } catch (UnexpectedValueException) {
            // 签名错误、alg 与固定算法不符、格式非法
            throw new BusinessException(ErrorCode::UNAUTHORIZED, '', 401);
        }

        // php-jwt 只负责签名与时间类 claim；这里显式要求整数 exp（没有有效期的声明即使签名合法也不能通过），
        // 并核对签发方；sub / sid 必须是合法 UUID，避免被伪造的字符串直接打进数据库
        $expiration = $claims->exp ?? null;
        $audience = $claims->aud ?? null;
        if (!is_int($expiration)
            || ($claims->iss ?? null) !== $this->issuer
            || !(is_string($audience) ? $audience === $this->audience : is_array($audience) && in_array($this->audience, $audience, true))
            || !is_string($claims->sub ?? null) || !Uuid::isValid($claims->sub)
            || !is_string($claims->sid ?? null) || !Uuid::isValid($claims->sid)) {
            throw new BusinessException(ErrorCode::UNAUTHORIZED, '', 401);
        }

        return [$claims->sub, $claims->sid];
    }

    private function issueAccessToken(string $userId, string $sessionId): string
    {
        $now = time();

        return JWT::encode([
            'iss' => $this->issuer,
            'aud' => $this->audience,
            'sub' => $userId,
            'sid' => $sessionId,
            'iat' => $now,
            'exp' => $now + $this->accessTtl,
        ], $this->secret, self::ALGORITHM);
    }

    private static function randomToken(): string
    {
        /** @noinspection PhpUnhandledExceptionInspection 安全随机源失效应交给全局异常处理器。 */
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * 查询构造器绑定 Carbon 时会按不带时区的 Y-m-d H:i:s 格式化，而应用时区与 PostgreSQL 会话时区可能不同；
     * 写入 / 比较时间列一律用带偏移的 ISO 字符串。Eloquent 模型自身的 $dateFormat 已是 Y-m-d H:i:sP，不受影响。
     */
    public static function dbTime(CarbonImmutable $time): string
    {
        return $time->format('Y-m-d\TH:i:sP');
    }
}
