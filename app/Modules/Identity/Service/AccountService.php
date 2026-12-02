<?php

namespace app\Modules\Identity\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Identity\Model\User;
use app\Modules\Identity\Model\UserRefreshToken;
use app\Modules\Identity\Model\UserSocialIdentity;
use app\Modules\Identity\Presenter\ProfilePresenter;
use app\Modules\Identity\Social\SocialVerifier;
use app\support\UuidV7;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use JsonException;
use Webman\Event\Event;

/**
 * 账号自助：真身资料、第三方绑定（不含解绑）与注销。
 *
 * 绑定与注销都必须先通过重新验证：reauth 票据绑定 user / sid 与动作，5 分钟单用途。
 * 写入在同一把 users 行锁下串行，加锁顺序与登录 / 刷新一致：users → user_refresh_tokens → user_social_identities → banned_identity_markers。
 */
final readonly class AccountService
{
    public function __construct(
        private TokenService $tokens,
        private TicketStore $tickets,
        private SocialVerifier $social,
        private BannedIdentityService $bannedIdentities,
    ) {
    }

    public function profile(string $userId): array
    {
        return ProfilePresenter::render($this->user($userId));
    }

    /**
     * @param array $patch 入口已校验的字段：nickname / bio / gender，缺省字段不出现
     */
    public function updateProfile(string $userId, array $patch): array
    {
        $user = $this->user($userId);
        $user->fill($patch)->save();

        return ProfilePresenter::render($user);
    }

    /** 只输出平台与绑定时间，不输出 openid / AppID */
    public function identities(string $userId): array
    {
        $identities = $this->user($userId)->socialIdentities()->orderBy('provider')->get()
            ->map(fn (UserSocialIdentity $identity): array => [
                'provider' => $identity->provider,
                'linked_at' => $identity->created_at?->utc()->toIso8601String(),
            ]);

        return ['identities' => $identities->all()];
    }

    /**
     * 绑定新平台：需要近期的重新验证票据 + 新平台的有效凭据。
     * - 与当前同一身份重复绑定：幂等成功
     * - 同一平台绑定另一身份：409
     * - 目标身份已绑定其他账号：409
     *
     * @throws JsonException
     * @noinspection PhpDocMissingThrowsInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。
     */
    public function bind(
        string $userId,
        string $sessionId,
        string $provider,
        string $reauthTicket,
        string $challenge,
        string $credential,
    ): array {
        // 两张票据都先于上游调用原子消费，且票据声明的动作必须是「绑定」；任何一步失败都不会写入绑定
        $this->tickets->consumeChallenge($challenge, TicketStore::PURPOSE_BIND, $provider, $userId, $sessionId);
        $this->tickets->consume(TicketStore::KIND_REAUTH, $reauthTicket, [
            'user_id' => $userId, 'sid' => $sessionId, 'action' => TicketStore::ACTION_BIND,
        ]);
        $identity = $this->social->verify($provider, $credential);

        try {
            /** @noinspection PhpUnhandledExceptionInspection 其他事务异常回滚后交给全局异常处理器。 */
            DB::transaction(function () use ($userId, $sessionId, $identity): void {
                // 上游往返期间会话可能已退出 / 被吊销，账号可能刚被封禁：按 users → session 的顺序加锁后重新确认
                $user = User::query()->whereKey($userId)->lockForUpdate()->first();
                if ($user === null) {
                    throw new BusinessException(ErrorCode::UNAUTHORIZED, '', 401);
                }
                $user->assertNotBanned();
                $this->tokens->lockActiveSession($userId, $sessionId);

                $existing = $user->socialIdentities()->where('provider', $identity->provider)->lockForUpdate()->first();
                if ($existing !== null) {
                    if ($existing->app_id === $identity->appId && $existing->openid === $identity->openid) {
                        return;
                    }
                    throw new BusinessException(ErrorCode::SOCIAL_IDENTITY_CONFLICT, '', 409);
                }

                $this->bannedIdentities->assertSocialNotBanned($identity->provider, $identity->appId, $identity->openid);
                UserSocialIdentity::query()->create([
                    'id' => UuidV7::generate(),
                    'user_id' => $userId,
                    'provider' => $identity->provider,
                    'app_id' => $identity->appId,
                    'openid' => $identity->openid,
                ]);
                // 原绑定可能在唯一索引等待期间随注销被删除。
                $this->bannedIdentities->assertSocialNotBanned($identity->provider, $identity->appId, $identity->openid);
            });
        } catch (UniqueConstraintViolationException) {
            $this->bannedIdentities->assertSocialNotBanned($identity->provider, $identity->appId, $identity->openid);
            throw new BusinessException(ErrorCode::SOCIAL_IDENTITY_CONFLICT, '', 409);
        }

        return $this->identities($userId);
    }

    /**
     * 注销当前账号：消费与本会话绑定、声明为「注销」的重新验证票据
     *
     * @throws JsonException
     */
    public function delete(string $userId, string $sessionId, string $reauthTicket): void
    {
        $this->tickets->consume(TicketStore::KIND_REAUTH, $reauthTicket, [
            'user_id' => $userId, 'sid' => $sessionId, 'action' => TicketStore::ACTION_DELETE,
        ]);
        $this->destroyUser($userId);
    }

    /**
     * 确认被封禁账号的注销申请：只认注销票据，不需要会话
     *
     * @throws JsonException
     */
    public function confirmDeletion(string $deletionTicket): void
    {
        $ticket = $this->tickets->consume(TicketStore::KIND_DELETION, $deletionTicket);
        $this->destroyUser($ticket['user_id']);
    }

    private function destroyUser(string $userId): void
    {
        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        DB::transaction(function () use ($userId): void {
            $user = User::query()->whereKey($userId)->lockForUpdate()->first();
            if ($user === null) {
                return;
            }
            if ($user->status === User::STATUS_BANNED) {
                // 级联删除也会锁会话行，先取得这些锁，再登记身份标记。
                UserRefreshToken::query()->where('user_id', $userId)->lockForUpdate()->get(['id']);
                $this->bannedIdentities->markUserSocialIdentities($userId, 'banned_account_deleted', preserveExistingActive: true);
            }

            // 分身、第三方绑定、设备推送关联与会话由外键随用户行在同一事务内删除。
            $user->delete();

            DB::afterCommit(static fn () => Event::emit('identity.user_sessions_revoked', [
                'user_id' => $userId, 'sid' => null, 'reason' => 'account_deleted',
            ]));
        });
    }

    private function user(string $userId): User
    {
        // 中间件刚校验过会话，这里查不到只可能是并发注销
        return User::query()->find($userId) ?? throw new BusinessException(ErrorCode::UNAUTHORIZED, '', 401);
    }
}
