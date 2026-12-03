<?php

declare(strict_types=1);

namespace app\Modules\Safety\Facade;

use app\Modules\Safety\Service\BlockService;
use app\Modules\Safety\Service\DeviceFingerprintService;
use app\Modules\Safety\Service\SensitiveWordFilter;
use Carbon\CarbonImmutable;

/**
 * SafetyFacade：组装拉黑、敏感词初筛与设备指纹封禁的对外门面。
 * 依赖的全是容器单例，自身无状态，容器装配 singleton。
 */
final readonly class SafetyFacade implements SafetyFacadeInterface
{
    public function __construct(
        private BlockService $blocks,
        private SensitiveWordFilter $sensitiveWords,
        private DeviceFingerprintService $fingerprints,
    ) {
    }

    public function isMutuallyBlocked(string $userA, string $userB): bool
    {
        return $this->blocks->isMutuallyBlocked($userA, $userB);
    }

    public function getMutuallyBlockedUserIds(string $userId): array
    {
        return $this->blocks->getMutuallyBlockedUserIds($userId);
    }

    public function filterAllowedUserIds(string $viewerUserId, array $candidateIds): array
    {
        return $this->blocks->filterAllowedUserIds($viewerUserId, $candidateIds);
    }

    public function assertTextSafe(string $text): void
    {
        $this->sensitiveWords->assertTextSafe($text);
    }

    public function lockUserPair(string $userA, string $userB): void
    {
        $this->blocks->lockUserPair($userA, $userB);
    }

    public function isDeviceBanned(string $deviceId): bool
    {
        return $this->fingerprints->isDeviceBanned($deviceId);
    }

    public function banDevice(string $deviceId, string $reason, ?CarbonImmutable $expiresAt = null, ?string $sourceUserId = null): void
    {
        $this->fingerprints->banDevice($deviceId, $reason, $expiresAt, $sourceUserId);
    }

    public function liftDeviceBan(string $deviceId): void
    {
        $this->fingerprints->liftDeviceBan($deviceId);
    }
}
