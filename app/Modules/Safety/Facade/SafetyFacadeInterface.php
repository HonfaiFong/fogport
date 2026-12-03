<?php

declare(strict_types=1);

namespace app\Modules\Safety\Facade;

use Carbon\CarbonImmutable;

/** Safety 对其他业务模块（Can / Chat / Admin 等）提供的受控接口。 */
interface SafetyFacadeInterface
{
    /** 双向拉黑判定：任一方向存在拉黑关系即 true */
    public function isMutuallyBlocked(string $userA, string $userB): bool;

    /** 用户的全量双向拉黑关联对端（捞罐 / 会话列表的批量过滤用） @return list<string> */
    public function getMutuallyBlockedUserIds(string $userId): array;

    /**
     * 过滤掉与 viewer 双向拉黑的候选，保留输入顺序。
     *
     * @param list<string> $candidateIds
     * @return list<string>
     */
    public function filterAllowedUserIds(string $viewerUserId, array $candidateIds): array;

    /** 敏感词初筛：命中抛 400 CONTENT_BLOCKED，文案固定不回显命中词 */
    public function assertTextSafe(string $text): void;

    /**
     * 同一真实用户对的 PG 事务咨询锁（Chat 与 Safety 共用的锁协议，键与载体 pair_key 域区分）：
     * 必须在 DB::transaction() 事务体开头调用，事务提交或回滚时自动释放。
     * 拉黑 / 解除拉黑与 Chat 的建聊、发送、亮相、已读共用这把锁串行同一用户对。
     */
    public function lockUserPair(string $userA, string $userB): void;

    /** 设备是否命中生效封禁（未解封且未过期；expires_at 为 NULL 表示永久） */
    public function isDeviceBanned(string $deviceId): bool;

    /**
     * 登记设备封禁：重复登记保留永久封禁或最晚 expires_at。
     * sourceUserId 仅作审计与按账号解封用；调用方在事务内调用时遵循既有锁顺序。
     */
    public function banDevice(string $deviceId, string $reason, ?CarbonImmutable $expiresAt = null, ?string $sourceUserId = null): void;

    /** 解封设备：写入 lifted_at；生效标记不存在时不做任何变更 */
    public function liftDeviceBan(string $deviceId): void;
}
