<?php

declare(strict_types=1);

namespace app\Modules\Identity\Facade;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Identity\Model\Persona;
use app\Modules\Identity\Model\User;
use app\Modules\Identity\Presenter\AuthorPresenter;
use app\Modules\Identity\Service\BannedIdentityService;
use app\Modules\Identity\Service\PersonaService;
use app\Modules\Identity\Service\PushDeviceService;
use app\Modules\Identity\Service\TokenService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;

final readonly class IdentityFacade implements IdentityFacadeInterface
{
    public function __construct(
        private PersonaService $personas,
        private PushDeviceService $devices,
        private TokenService $tokens,
        private BannedIdentityService $bannedIdentities,
    ) {
    }

    public function assertAuthorAllowed(string $userId, string $mode, ?string $personaId): void
    {
        // 旧公开契约（01-identity）：存在 + 未封禁 + 分身归属；禁言不禁阅读资格与既有用法，
        // 禁言的写路径拦截由 assertAuthorAllowedForWrite / assertCanSpeak 负责
        $user = User::query()->find($userId) ?? self::userNotFound();
        $user->assertNotBanned();
        self::assertModeAndPersona($userId, $mode, $personaId);
    }

    public function assertAuthorAllowedForWrite(string $userId, string $mode, ?string $personaId): void
    {
        // 发言类写路径的统一前置：先锁用户行（行锁顺序 users → personas），复核封禁 + 禁言 + 分身归属
        $user = User::query()->whereKey($userId)->lockForUpdate()->first() ?? self::userNotFound();
        self::assertSpeakingUser($user);
        self::assertModeAndPersona($userId, $mode, $personaId);
    }

    /** 账号资格：封禁与禁言都不能发言（写路径口径，复用同一规则避免双份实现漂移） */
    private static function assertSpeakingUser(User $user): void
    {
        $user->assertNotBanned();
        if ($user->purge_at !== null) {
            throw new BusinessException(ErrorCode::TOKEN_REVOKED, '', 401);
        }
        if ($user->status === User::STATUS_MUTED) {
            throw new BusinessException(ErrorCode::FORBIDDEN, '账号已被禁言', 403);
        }
    }

    /** 身份模式与分身归属（REAL 直接放行；PERSONA 必须是本人有效分身） */
    private function assertModeAndPersona(string $userId, string $mode, ?string $personaId): void
    {
        if ($mode === 'REAL') {
            return;
        }
        if ($mode !== 'PERSONA') {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '身份模式无效', 400);
        }

        $this->personas->assertOwned($userId, $personaId
            ?? throw new BusinessException(ErrorCode::PERSONA_NOT_FOUND, '分身不存在', 404));
    }

    public function renderAuthorsBatch(array $specs): array
    {
        $userIds = [];
        $personaIds = [];
        foreach ($specs as $spec) {
            if ($spec['mode'] === 'REAL' && self::isUuid($spec['user_id'])) {
                $userIds[] = strtolower($spec['user_id']);
            } elseif ($spec['mode'] === 'PERSONA' && self::isUuid($spec['persona_id'])) {
                $personaIds[] = strtolower($spec['persona_id']);
            }
        }

        $users = $userIds === [] ? [] : User::query()
            ->whereKey(array_unique($userIds))->get(['id', 'nickname', 'avatar_media_id', 'is_guardian'])->keyBy('id');
        // 软删的分身仍用于历史展示。
        $personas = $personaIds === [] ? [] : Persona::query()
            ->whereKey(array_unique($personaIds))->get(['id', 'alias_name', 'avatar_code', 'mood_tag'])->keyBy('id');

        // array_map 单数组调用保留原键，作者渲染与输入 specs 一一对应
        return array_map(
            fn (array $spec): array => match ($spec['mode']) {
                'REAL' => AuthorPresenter::renderReal(
                    $users[strtolower($spec['user_id'])] ?? null,
                    $spec['show_guardian'] ?? false,
                ),
                'PERSONA' => AuthorPresenter::renderPersona(
                    $personas[strtolower($spec['persona_id'])] ?? null,
                    $spec['scoped_token'],
                    $spec['is_op'] ?? false,
                ),
                default => throw new InvalidArgumentException('身份模式无效'),
            },
            $specs,
        );
    }

    public function renderConversationPeersBatch(array $specs): array
    {
        // 亮相成员批量读真身；未亮相分身成员批量读分身（含软删除：历史按删除前资料展示）
        $userIds = [];
        $personaIds = [];
        foreach ($specs as $spec) {
            if ($spec['revealed']) {
                $userIds[] = strtolower($spec['user_id']);
            } elseif (self::isUuid((string) ($spec['persona_id'] ?? ''))) {
                $personaIds[] = strtolower((string) $spec['persona_id']);
            }
        }

        $users = $userIds === [] ? [] : User::query()
            ->whereKey(array_unique($userIds))->get(['id', 'nickname', 'avatar_media_id', 'is_guardian'])->keyBy('id');
        $personas = $personaIds === [] ? [] : Persona::query()
            ->whereKey(array_unique($personaIds))->get(['id', 'alias_name', 'avatar_code', 'mood_tag'])->keyBy('id');

        return array_map(
            fn (array $spec): array => AuthorPresenter::renderConversationPeer(
                $spec['revealed'],
                $users[strtolower($spec['user_id'])] ?? null,
                $personas[strtolower((string) ($spec['persona_id'] ?? ''))] ?? null,
            ),
            $specs,
        );
    }

    public function assertCanSpeak(string $userId): void
    {
        $user = User::query()->find($userId) ?? self::userNotFound();
        self::assertSpeakingUser($user);
    }

    public function isUserActive(string $userId): bool
    {
        return User::query()->whereKey($userId)->active()->exists();
    }

    public function getTrustScore(string $userId): int
    {
        $score = User::query()->whereKey($userId)->value('trust_score');
        if ($score === null) {
            self::userNotFound();
        }

        return (int) $score;
    }

    public function banUser(string $userId, string $reason, ?CarbonImmutable $expiresAt = null): void
    {
        /** @noinspection PhpUnhandledExceptionInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。 */
        DB::transaction(function () use ($userId, $reason, $expiresAt): void {
            $user = User::query()->whereKey($userId)->lockForUpdate()->first() ?? self::userNotFound();
            $user->status = User::STATUS_BANNED;
            $user->save();
            $this->tokens->revokeAll($userId, 'account_banned');
            $this->bannedIdentities->markUserSocialIdentities($userId, $reason, $expiresAt);
        });
    }

    public function unbanUser(string $userId): void
    {
        /** @noinspection PhpUnhandledExceptionInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。 */
        DB::transaction(function () use ($userId): void {
            $user = User::query()->whereKey($userId)->lockForUpdate()->first();
            if ($user?->status === User::STATUS_BANNED) {
                $user->status = User::STATUS_NORMAL;
                $user->save();
            }

            // 源账号可能已注销，仍可按原 UUID 解封留下的标记。
            $this->bannedIdentities->liftByUser($userId);
        });
    }

    public function muteUser(string $userId): void
    {
        User::query()->whereKey($userId)->where('status', User::STATUS_NORMAL)->update(['status' => User::STATUS_MUTED]);
    }

    public function unmuteUser(string $userId): void
    {
        User::query()->whereKey($userId)->where('status', User::STATUS_MUTED)->update(['status' => User::STATUS_NORMAL]);
    }

    public function getPushDevices(string $userId): array
    {
        return $this->devices->listForUser($userId);
    }

    private static function isUuid(string $id): bool
    {
        return strlen($id) === 36 && Uuid::isValid($id);
    }

    private static function userNotFound(): never
    {
        throw new BusinessException(ErrorCode::NOT_FOUND, '账号不存在', 404);
    }
}
