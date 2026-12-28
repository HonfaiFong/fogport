<?php

namespace app\Modules\Identity\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Identity\Contract\UserBlockCheckerInterface;
use app\Modules\Identity\Facade\DeletionFacade;
use app\Modules\Identity\Model\AccountDeletion;
use app\Modules\Identity\Model\User;
use app\Modules\Identity\Model\UserRefreshToken;
use app\Modules\Identity\Model\UserSocialIdentity;
use app\Modules\Identity\Presenter\ProfilePresenter;
use app\Modules\Identity\Social\SocialVerifier;
use app\Modules\Media\Facade\MediaFacade;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use JsonException;
use Ramsey\Uuid\Uuid;
use Throwable;
use Webman\Event\Event;

/**
 * 账号自助：真身资料、公开主页、第三方绑定（不含解绑）与注销。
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
        private UserBlockCheckerInterface $blocks,
    ) {
    }

    public function profile(string $userId): array
    {
        return ProfilePresenter::render($this->user($userId));
    }

    /**
     * 公开真身主页：GET /v1/users/{userId}。
     *
     * 防枚举统一口径：非法 UUID、双向拉黑、账号不存在或已封禁一律 404「账号不存在」，
     * 不区分具体原因（不向请求方泄露「存在但被拉黑」）。看自己放行（自己不可能与自己互拉黑）。
     * PostgreSQL UUID 比较不区分大小写，但缓存键与集合比较区分：拉黑检查一律用
     * 库内规范化的小写 user->id，避免大写入参绕过拉黑判定或分裂 Redis 缓存键。
     *
     * @throws BusinessException 404 NOT_FOUND
     */
    public function publicProfile(string $viewerUserId, string $targetUserId): array
    {
        if (strlen($targetUserId) !== 36 || !Uuid::isValid($targetUserId)) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '账号不存在', 404);
        }
        $user = User::query()->find($targetUserId);
        if ($user === null || $user->purge_at !== null || $user->status === User::STATUS_BANNED) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '账号不存在', 404);
        }
        $viewerId = strtolower($viewerUserId);
        if ($viewerId !== $user->id && $this->blocks->isMutuallyBlocked($viewerId, $user->id)) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '账号不存在', 404);
        }

        return ProfilePresenter::render($user);
    }

    /**
     * @param array $patch 入口已校验的字段：nickname / bio / gender，缺省字段不出现
     * @throws BusinessException 账号不存在或当前登录态失效（401）
     * @noinspection PhpDocMissingThrowsInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。
     */
    public function updateProfile(string $userId, array $patch): array
    {
        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        return DB::transaction(function () use ($userId, $patch): array {
            $user = User::query()->whereKey($userId)->active()->lockForUpdate()->first()
                ?? throw new BusinessException(ErrorCode::UNAUTHORIZED, '', 401);
            if (array_key_exists('avatar_media_id', $patch)) {
                $id = $patch['avatar_media_id'];
                unset($patch['avatar_media_id']);
                if ($user->avatar_media_id !== $id) {
                    MediaFacade::release('AVATAR', $userId);
                    if ($id !== null) {
                        MediaFacade::bind($userId, 'AVATAR', $id, $userId);
                    }
                    $user->avatar_media_id = $id;
                }
            }
            $user->fill($patch)->save();

            return ProfilePresenter::render($user);
        });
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
     * 与封禁票据入口的区别：普通注销携带会话（票据绑定 user/sid），删除事务内会
     * 按锁序复核该会话仍然有效——票据消费与拿锁之间会话被退出 / 吊销时按现有
     * 401 TOKEN_REVOKED 语义拒绝，不删除任何数据、不发注销事件。
     *
     * @throws JsonException
     */
    public function delete(string $userId, string $sessionId, string $reauthTicket): void
    {
        $this->tickets->consume(TicketStore::KIND_REAUTH, $reauthTicket, [
            'user_id' => $userId, 'sid' => $sessionId, 'action' => TicketStore::ACTION_DELETE,
        ]);
        $this->scheduleDeletion($userId, $sessionId);
    }

    /**
     * 确认被封禁账号的注销申请：只认注销票据，不需要会话。
     *
     * 保留封禁票据的现有发放条件（仅 STATUS_BANNED 账号可申请）与生命周期（5 分钟
     * 一次性）；解封后票据是否继续有效是待决产品项，在此之前票据本身不校验账号状态。
     *
     * @throws JsonException
     */
    public function confirmDeletion(string $deletionTicket): void
    {
        $ticket = $this->tickets->consume(TicketStore::KIND_DELETION, $deletionTicket);
        $this->scheduleDeletion($ticket['user_id']);
    }

    private function scheduleDeletion(string $userId, ?string $sessionId = null): void
    {
        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        DB::transaction(function () use ($userId, $sessionId): void {
            $user = User::query()->whereKey($userId)->lockForUpdate()->first();
            if ($user === null) {
                if ($sessionId !== null) {
                    // 普通入口：用户行已消失只可能是并发注销完成（会话随级联删除），
                    // 复核不了会话，按现有 401 语义拒绝；封禁票据入口保持幂等返回。
                    throw new BusinessException(ErrorCode::TOKEN_REVOKED, '', 401);
                }
                return;
            }
            // 票据消费到拿锁之间账号可能刚被封禁、会话可能刚被退出 / 全端吊销：
            // 与 bind 相同的复核顺序（users → user_refresh_tokens），任何一项不过都在删除前失败。
            if ($sessionId !== null) {
                $user->assertNotBanned();
                $this->tokens->lockActiveSession($userId, $sessionId);
            }
            if ($user->purge_at === null) {
                $user->purge_at = CarbonImmutable::now()->addMonthNoOverflow();
                $user->save();
                $this->tokens->revokeAll($userId, 'account_deleted');
            }
        });
    }

    /** 到期先落注销标记再删主体，跨模块清理由定时进程按标记重试。 */
    public function finalizeDue(): void
    {
        $ids = User::query()->whereRaw('purge_at <= CURRENT_TIMESTAMP')
            ->whereRaw('(purge_retry_at IS NULL OR purge_retry_at <= CURRENT_TIMESTAMP)')
            ->oldest('purge_at')->limit(100)->pluck('id');
        foreach ($ids as $id) {
            try {
                DB::transaction(function () use ($id): void {
                    $user = User::query()->whereKey($id)->whereRaw('purge_at <= clock_timestamp()')->lockForUpdate()->first();
                    if (!$user) {
                        return;
                    }
                    if ($user->status === User::STATUS_BANNED) {
                        UserRefreshToken::query()->where('user_id', $id)->lockForUpdate()->get(['id']);
                        $this->bannedIdentities->markUserSocialIdentities($id, 'banned_account_deleted', preserveExistingActive: true);
                    }
                    AccountDeletion::query()->insert(['user_id' => $id]);
                    MediaFacade::release('AVATAR', $id);
                    $user->delete();
                    DB::afterCommit(static fn () => Event::emit('identity.user_deleted', ['user_id' => $id]));
                });
            } catch (Throwable $e) {
                DeletionFacade::retry($id, $e, true);
            }
        }
    }

    private function user(string $userId): User
    {
        // 中间件刚校验过会话，这里查不到只可能是并发注销
        return User::query()->find($userId) ?? throw new BusinessException(ErrorCode::UNAUTHORIZED, '', 401);
    }
}
