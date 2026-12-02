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
     * 调用方在同一事务内先锁 users 行，再处理会话。本方法按绑定 → 标记的顺序加行锁写入，
     * 对每条绑定：无未解封标记则创建；有则覆盖来源 / 原因并合并截止时间（永久优先，否则取最晚）。
     * 注销兜底（$preserveExistingActive）只覆盖已过期的标记，仍在生效期的保留原记录。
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

        $now = CarbonImmutable::now();
        $marked = 0;
        foreach ($bindings as $binding) {
            $identityHash = $this->hashSocial($binding->provider, $binding->app_id, $binding->openid);
            // 部分唯一索引覆盖尚未解封的记录（包括已过期记录）；先锁行再决定新建还是合并
            $existing = BannedIdentityMarker::query()
                ->where('identity_type', $binding->provider)
                ->where('identity_hash', $identityHash)
                ->whereNull('lifted_at')
                ->lockForUpdate()
                ->first();

            if ($existing === null) {
                BannedIdentityMarker::query()->create([
                    'id' => UuidV7::generate(),
                    'identity_type' => $binding->provider,
                    'identity_hash' => $identityHash,
                    'source_user_id' => $userId,
                    'reason' => $reason,
                    'expires_at' => $expiresAt,
                    'created_at' => $now,
                ]);
                $marked++;
                continue;
            }

            if ($preserveExistingActive && ($existing->expires_at === null || $existing->expires_at->greaterThan($now))) {
                continue;
            }

            $existing->source_user_id = $userId;
            $existing->reason = $reason;
            $existing->expires_at = self::mergeExpiresAt($existing->expires_at, $expiresAt);
            $existing->save();
            $marked++;
        }

        return $marked;
    }

    public function liftByUser(string $userId): int
    {
        return BannedIdentityMarker::query()->active()->where('source_user_id', $userId)
            ->update(['lifted_at' => CarbonImmutable::now()->format('Y-m-d\TH:i:s.uP')]);
    }

    public function liftMarker(string $markerId): void
    {
        BannedIdentityMarker::query()->active()->whereKey($markerId)
            ->update(['lifted_at' => CarbonImmutable::now()->format('Y-m-d\TH:i:s.uP')]);
    }

    /** 合并截止时间：任一侧为 NULL 表示永久（覆盖时限封禁）；否则保留最晚截止 */
    private static function mergeExpiresAt(?CarbonImmutable $current, ?CarbonImmutable $incoming): ?CarbonImmutable
    {
        if ($current === null || $incoming === null) {
            return null;
        }

        return $current->greaterThan($incoming) ? $current : $incoming;
    }
}
