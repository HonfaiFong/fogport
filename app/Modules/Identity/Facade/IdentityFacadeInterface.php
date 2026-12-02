<?php

declare(strict_types=1);

namespace app\Modules\Identity\Facade;

use Carbon\CarbonImmutable;

/** Identity 对其他业务模块提供的受控接口。 */
interface IdentityFacadeInterface
{
    public function assertAuthorAllowed(string $userId, string $mode, ?string $personaId): void;

    /**
     * 发言类写路径（发罐头 / 评论等）的统一前置：在调用方事务内先锁用户行
     * （行锁顺序 users → personas），复核封禁、禁言与分身归属（REAL 或 PERSONA）。
     */
    public function assertAuthorAllowedForWrite(string $userId, string $mode, ?string $personaId): void;

    /**
     * @param array<array-key, array{mode: 'REAL', user_id: string, show_guardian?: bool}
     *     |array{mode: 'PERSONA', persona_id: string, scoped_token: string, is_op?: bool}> $specs
     * @return array<array-key, array> 保留输入的键与顺序。
     */
    public function renderAuthorsBatch(array $specs): array;

    public function assertCanSpeak(string $userId): void;

    /** 正常和禁言账号均可登录；已注销或被封禁的账号返回 false。 */
    public function isUserActive(string $userId): bool;

    public function getTrustScore(string $userId): int;

    public function banUser(string $userId, string $reason, ?CarbonImmutable $expiresAt = null): void;

    public function unbanUser(string $userId): void;

    public function muteUser(string $userId): void;

    public function unmuteUser(string $userId): void;

    /** @return list<array{platform: string, vendor: string, push_token: string, device_id: string}> */
    public function getPushDevices(string $userId): array;
}
