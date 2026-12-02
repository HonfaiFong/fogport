<?php

declare(strict_types=1);

namespace app\Modules\Identity\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Identity\Model\BannedIdentityMarker;
use app\Modules\Identity\Model\UserSocialIdentity;
use app\support\HmacSigner;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final readonly class BannedIdentityService
{
    public function __construct(private string $secret)
    {
    }

    public function hashSocial(string $provider, string $appId, string $openid): string
    {
        return HmacSigner::sha256("$provider:$appId:$openid", $this->secret);
    }

    public function assertSocialNotBanned(string $provider, string $appId, string $openid): void
    {
        if (BannedIdentityMarker::query()
            ->active()
            ->where('identity_type', $provider)
            ->where('identity_hash', $this->hashSocial($provider, $appId, $openid))
            ->exists()) {
            throw new BusinessException(ErrorCode::ACCOUNT_BANNED, '', 403);
        }
    }

    /**
     * 调用方在同一事务内先锁 users 行，再处理会话。本方法按绑定 → 标记的顺序写入。
     * 注销兜底只补写缺失或已过期的标记。
     */
    public function markUserSocialIdentities(
        string $userId,
        string $reason,
        ?CarbonImmutable $expiresAt = null,
        bool $preserveExistingActive = false,
    ): int {
        $bindings = UserSocialIdentity::query()->where('user_id', $userId)->orderBy('provider')->lockForUpdate()->get();
        if ($bindings->isEmpty()) {
            return 0;
        }

        $values = [];
        $parameters = [];
        foreach ($bindings as $binding) {
            $values[] = '(?, ?, ?, ?, ?, ?, NOW())';
            array_push(
                $parameters,
                UuidV7::generate(),
                $binding->provider,
                $this->hashSocial($binding->provider, $binding->app_id, $binding->openid),
                $userId,
                $reason,
                $expiresAt?->format('Y-m-d\\TH:i:s.uP'),
            );
        }

        // 部分唯一索引覆盖尚未解封的记录（包括已过期记录），重新封禁时延长有效期。
        // 冲突行必定未解封。只有截止时间已到的记录允许被注销兜底覆盖（NULL 表示永久）。
        $updateCondition = $preserveExistingActive ? ' WHERE banned_identity_markers.expires_at <= NOW()' : '';

        return DB::affectingStatement(
            'INSERT INTO banned_identity_markers (id, identity_type, identity_hash, source_user_id, reason, expires_at, created_at)
             VALUES ' . implode(', ', $values) . '
             ON CONFLICT (identity_type, identity_hash) WHERE lifted_at IS NULL DO UPDATE SET
                source_user_id = EXCLUDED.source_user_id,
                reason = EXCLUDED.reason,
                expires_at = CASE
                    WHEN banned_identity_markers.expires_at IS NULL OR EXCLUDED.expires_at IS NULL THEN NULL
                    ELSE GREATEST(banned_identity_markers.expires_at, EXCLUDED.expires_at)
                END' . $updateCondition,
            $parameters,
        );
    }

    public function liftByUser(string $userId): int
    {
        return BannedIdentityMarker::query()->active()->where('source_user_id', $userId)
            ->update(['lifted_at' => DB::raw('NOW()')]);
    }

    public function liftMarker(string $markerId): void
    {
        BannedIdentityMarker::query()->active()->whereKey($markerId)
            ->update(['lifted_at' => DB::raw('NOW()')]);
    }
}
