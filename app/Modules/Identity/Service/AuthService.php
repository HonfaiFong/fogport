<?php

namespace app\Modules\Identity\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Identity\DTO\IssuedTokens;
use app\Modules\Identity\Model\User;
use app\Modules\Identity\Model\UserSocialIdentity;
use app\Modules\Identity\Presenter\ProfilePresenter;
use app\Modules\Identity\Social\SocialVerifier;
use app\Modules\Identity\Social\VerifiedIdentity;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * 第三方登录主流程，以及会话刷新 / 退出、重新验证票据、被封禁账号的注销申请。
 *
 * 登录：挑战（一次性、绑定用途与平台）→ 平台凭据换已验证身份 → 已绑定则签发会话，
 * 未绑定只发 5 分钟注册票据；用户显式确认协议版本后才在同一事务内创建 用户 + 绑定 + 会话。
 *
 * 约定：上游调用永远发生在数据库事务之外；加锁顺序统一为 users → user_refresh_tokens → user_social_identities → banned_identity_markers。
 */
final class AuthService
{
    private const array PURPOSES = [
        TicketStore::PURPOSE_LOGIN,
        TicketStore::PURPOSE_BIND,
        TicketStore::PURPOSE_REAUTH,
        TicketStore::PURPOSE_DELETE,
    ];

    public function __construct(
        private readonly array $config,
        private readonly TokenService $tokens,
        private readonly TicketStore $tickets,
        private readonly SocialVerifier $social,
        private readonly BannedIdentityService $bannedIdentities,
    ) {
    }

    /**
     * 签发第三方登录挑战。绑定 / 重新验证的用途必须携带当前登录态，并与用户、会话绑定。
     *
     * @throws JsonException
     */
    public function createChallenge(string $provider, string $purpose, ?string $userId, ?string $sessionId): array
    {
        if (!in_array($purpose, self::PURPOSES, true)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '不支持的用途', 400);
        }
        $this->social->assertAvailable($provider);

        $needsSession = $purpose === TicketStore::PURPOSE_BIND || $purpose === TicketStore::PURPOSE_REAUTH;
        if ($needsSession && ($userId === null || $sessionId === null)) {
            throw new BusinessException(ErrorCode::UNAUTHORIZED, '', 401);
        }

        return [
            'challenge' => $this->tickets->issue(TicketStore::KIND_CHALLENGE, $needsSession
                ? ['purpose' => $purpose, 'provider' => $provider, 'user_id' => $userId, 'sid' => $sessionId]
                : ['purpose' => $purpose, 'provider' => $provider]),
            'provider' => $provider,
            'purpose' => $purpose,
            'expires_in' => $this->config['ticket_ttl'],
        ];
    }

    /**
     * 已绑定用户：校验账号状态后签发双 Token；未知用户：返回 5 分钟一次性注册票据，不签发任何 JWT。
     *
     * @throws JsonException
     */
    public function socialLogin(string $provider, string $challenge, string $credential): array
    {
        $this->tickets->consumeChallenge($challenge, TicketStore::PURPOSE_LOGIN, $provider);
        $identity = $this->social->verify($provider, $credential);

        // 查到绑定之后账号随即被注销时身份已释放，转入注册
        $issued = $this->openSession($this->findBinding($identity)?->user_id, true);

        return $issued === null ? $this->registrationPayload($identity) : $this->sessionPayload(...$issued);
    }

    /**
     * 用户显式确认协议与隐私版本后注册：同一事务内创建用户、绑定与首个会话。
     *
     * 版本不匹配是客户端可修正的参数错误，所以先校验再消费票据，不会白白烧掉票据。
     *
     * @return array{created: bool, data: array} created 为 true 表示本次新建了账号；为 false 表示同一身份在登录与
     *         注册之间已被另一端抢先注册，本次复用了那个已存在的账号（自己的事务已回滚：不覆盖它的资料，也不留孤儿用户）
     * @throws JsonException
     * @noinspection PhpDocMissingThrowsInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。
     */
    public function register(string $ticket, string $termsVersion, string $privacyVersion): array
    {
        if ($termsVersion !== $this->config['terms_version'] || $privacyVersion !== $this->config['privacy_version']) {
            throw new BusinessException(ErrorCode::TERMS_VERSION_MISMATCH, '', 400);
        }

        $identity = $this->tickets->consume(TicketStore::KIND_REGISTER, $ticket);

        try {
            /** @noinspection PhpUnhandledExceptionInspection 其他事务异常回滚后交给全局异常处理器。 */
            [$user, $tokens] = DB::transaction(function () use ($identity, $termsVersion, $privacyVersion): array {
                $this->bannedIdentities->assertSocialNotBanned($identity['provider'], $identity['app_id'], $identity['openid']);
                $user = User::query()->create([
                    'id' => UuidV7::generate(),
                    'nickname' => $this->config['default_nickname'],
                    'status' => User::STATUS_NORMAL,
                    'terms_version' => $termsVersion,
                    'privacy_version' => $privacyVersion,
                    'terms_accepted_at' => CarbonImmutable::now(),
                ]);
                $tokens = $this->tokens->issueSession($user->id);
                // 关系模型 UserSocialIdentity::$fillable 已含全部键（provider/app_id/openid）。
                $user->socialIdentities()->create([
                    'id' => UuidV7::generate(),
                    'provider' => $identity['provider'],
                    'app_id' => $identity['app_id'],
                    'openid' => $identity['openid'],
                ]);

                // 唯一索引可能等到原绑定随注销提交后才允许写入，此时必须看到一同提交的封禁标记。
                $this->bannedIdentities->assertSocialNotBanned($identity['provider'], $identity['app_id'], $identity['openid']);

                return [$user, $tokens];
            });

            return ['created' => true, 'data' => $this->sessionPayload($user, $tokens)];
        } catch (UniqueConstraintViolationException $e) {
            // 并发注册撞上同一身份：事务已整体回滚。只有冲突的确实是这个身份时才转为复用已建立的账号，
            // 否则说明是别的约束问题，原样抛出
            $binding = $this->findBinding(new VerifiedIdentity($identity['provider'], $identity['app_id'], $identity['openid']));
            $issued = $this->openSession($binding?->user_id);
            if ($issued === null) {
                $this->bannedIdentities->assertSocialNotBanned($identity['provider'], $identity['app_id'], $identity['openid']);
                throw $e;
            }

            return ['created' => false, 'data' => $this->sessionPayload(...$issued)];
        }
    }

    /**
     * 重新验证已有绑定，签发 5 分钟单用途操作票据，只能用于签发时声明的动作（绑定新平台 / 注销）。
     * 平台凭据必须映射到本人已有的那条绑定。
     *
     * @throws JsonException
     * @noinspection PhpDocMissingThrowsInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。
     */
    public function reauth(string $provider, string $challenge, string $credential, string $userId, string $sessionId, string $action): array
    {
        if (!in_array($action, [TicketStore::ACTION_BIND, TicketStore::ACTION_DELETE], true)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '不支持的操作', 400);
        }

        $this->social->assertAvailable($provider);
        if (!($this->config['social']['providers'][$provider]['allow_reauth'] ?? true)) {
            throw new BusinessException(ErrorCode::FORBIDDEN, '该平台暂不支持重新验证', 403);
        }

        $this->tickets->consumeChallenge($challenge, TicketStore::PURPOSE_REAUTH, $provider, $userId, $sessionId);
        $identity = $this->social->verify($provider, $credential);

        /** @noinspection PhpUnhandledExceptionInspection 其他事务异常回滚后交给全局异常处理器。 */
        DB::transaction(function () use ($identity, $userId, $sessionId): void {
            $user = User::query()->whereKey($userId)->lockForUpdate()->first()
                ?? throw new BusinessException(ErrorCode::UNAUTHORIZED, '', 401);
            $user->assertNotBanned();
            $this->tokens->lockActiveSession($userId, $sessionId);

            $binding = $user->socialIdentities()->where('provider', $identity->provider)->lockForUpdate()->first();
            if ($binding === null || $binding->app_id !== $identity->appId || $binding->openid !== $identity->openid) {
                throw new BusinessException(ErrorCode::FORBIDDEN, '该第三方账号与当前账号的绑定不一致', 403);
            }
        });

        return [
            'reauth_ticket' => $this->tickets->issue(TicketStore::KIND_REAUTH, [
                'user_id' => $userId,
                'sid' => $sessionId,
                'action' => $action,
            ]),
            'expires_in' => $this->config['ticket_ttl'],
        ];
    }

    /**
     * 被封禁账号的注销申请入口（无需会话）：凭已绑定的平台身份签发 5 分钟单用途注销票据。
     * 只发给封禁账号，且不签发任何 JWT；未封禁的账号走登录后的 DELETE /me。
     *
     * @throws JsonException
     */
    public function requestDeletion(string $provider, string $challenge, string $credential): array
    {
        $this->tickets->consumeChallenge($challenge, TicketStore::PURPOSE_DELETE, $provider);
        $identity = $this->social->verify($provider, $credential);

        $bindingUserId = $this->findBinding($identity)?->user_id;
        $user = $bindingUserId === null ? null : User::query()->find($bindingUserId);
        if ($user === null || $user->status !== User::STATUS_BANNED) {
            throw new BusinessException(ErrorCode::FORBIDDEN, '仅被封禁的账号可通过此入口申请注销', 403);
        }

        return [
            'deletion_ticket' => $this->tickets->issue(TicketStore::KIND_DELETION, ['user_id' => $user->id]),
            'expires_in' => $this->config['ticket_ttl'],
        ];
    }

    private function findBinding(VerifiedIdentity $identity): ?UserSocialIdentity
    {
        return UserSocialIdentity::query()->forIdentity($identity->provider, $identity->appId, $identity->openid)->first();
    }

    /**
     * 锁用户行 → 校验账号状态 → 签发会话，与绑定、注销、刷新、并发登录按同一把行锁串行。
     * 账号已不存在（例如查到绑定后随即被注销）时返回 null。
     *
     * @return array|null [User, IssuedTokens]
     * @noinspection PhpDocMissingThrowsInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。
     */
    private function openSession(?string $userId, bool $login = false): ?array
    {
        if ($userId === null) {
            return null;
        }

        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        return DB::transaction(function () use ($userId, $login): ?array {
            $user = User::query()->whereKey($userId)->lockForUpdate()->first();
            if ($user === null) {
                return null;
            }
            $user->assertNotBanned();

            if ($user->purge_at !== null) {
                if (!$login || !User::query()->whereKey($userId)->whereRaw('purge_at > clock_timestamp()')->update(['purge_at' => null, 'purge_retry_at' => null, 'purge_attempts' => 0])) {
                    throw new BusinessException(ErrorCode::FORBIDDEN, '账号正在注销', 403);
                }
                $user->purge_at = null;
            }

            return [$user, $this->tokens->issueSession($user->id)];
        });
    }

    private function sessionPayload(User $user, IssuedTokens $tokens): array
    {
        return $tokens->toArray() + ['user' => ProfilePresenter::render($user)];
    }

    /** @throws JsonException */
    private function registrationPayload(VerifiedIdentity $identity): array
    {
        $this->bannedIdentities->assertSocialNotBanned($identity->provider, $identity->appId, $identity->openid);

        return [
            'registration_ticket' => $this->tickets->issue(TicketStore::KIND_REGISTER, [
                'provider' => $identity->provider,
                'app_id' => $identity->appId,
                'openid' => $identity->openid,
            ]),
            'expires_in' => $this->config['ticket_ttl'],
        ];
    }
}
