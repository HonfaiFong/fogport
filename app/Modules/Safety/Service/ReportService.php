<?php

declare(strict_types=1);

namespace app\Modules\Safety\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use app\Modules\Safety\Contract\ReportModerationHandlerInterface;
use app\Modules\Safety\Model\Report;
use app\support\DbLock;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Webman\Event\Event;

/**
 * 举报与众包自动处置（罐头英雄机制）。
 *
 * 并发约定：同一目标的举报写入、阈值判定与异步机审全程由 PG 事务级咨询锁
 * `DbLock::advisoryXactLock("{target_type}:{target_id}")` 串行——在 DB::transaction() 事务体开头获取，
 * 事务提交或回滚时自动释放；重复举报靠 (reporter_id, target_type, target_id) 唯一约束兜底 409。
 * 仅 CAN / COMMENT 支持自动处置；CONVERSATION 只落库等待人工复核。
 * 响应不暴露累计权重，防止探测阈值进度。依赖 TargetRegistry 与 IdentityFacade，容器装配 bind。
 */
final readonly class ReportService
{
    public const array REASONS = [Report::REASON_YP, Report::REASON_HARASSMENT, Report::REASON_AD, Report::REASON_PORN];

    public function __construct(
        private TargetRegistry $registry,
        private IdentityFacadeInterface $identity,
        private int $autoModerationThreshold,
    ) {
    }

    /**
     * 提交举报。达到阈值时在同一事务内执行自动处置并把相关举报结案。
     *
     * @return array{id: string, target_type: string, target_id: string, status: int}
     * @throws BusinessException 目标不存在 404 / 自举报 400 / 重复举报 30004
     * @noinspection PhpDocMissingThrowsInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。
     */
    public function submit(string $reporterId, string $targetType, string $targetId, string $reason): array
    {
        if (!in_array($reason, self::REASONS, true)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '举报原因无效', 400);
        }
        // 目标 UUID 一律小写归一化：解析、载体级咨询锁、落库与提交后事件全程同一小写串，
        // 大小写混用不会分裂 DbLock 锁键（hashtextextended 按字节比较，大小写敏感）
        $targetId = strtolower($targetId);
        // 反查目标（未注册 / 不存在 404）；禁自举报
        $resolved = $this->registry->resolve($targetType, $targetId, $reporterId);
        if ($resolved->targetUserId === $reporterId) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '不能举报自己的内容', 400);
        }

        // 权重在事务外取得：普通用户保底 1，高信任用户最多 trust_score
        $weight = max(1, $this->identity->getTrustScore($reporterId));
        $handler = $this->registry->handler($targetType);
        $autoModerate = $handler !== null && $handler->supportsAutoModeration();
        $reportId = UuidV7::generate();
        $now = CarbonImmutable::now();

        try {
            /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
            $status = DB::transaction(function () use ($reportId, $reporterId, $targetType, $targetId, $resolved, $reason, $weight, $handler, $autoModerate, $now): int {
                // 同一目标的举报写入、阈值判定与异步机审全程共用载体级 PG 事务咨询锁
                // （事务体开头获取，提交或回滚时自动释放），并发下精确触发一次
                DbLock::advisoryXactLock("$targetType:$targetId");

                Report::query()->create([
                    'id' => $reportId,
                    'reporter_id' => $reporterId,
                    'target_type' => $targetType,
                    'target_id' => $targetId,
                    'target_user_id' => $resolved->targetUserId,
                    'reason' => $reason,
                    'weight' => $weight,
                    'status' => Report::STATUS_PENDING,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $action = $autoModerate ? $this->moderateIfThresholdReached($handler, $targetType, $targetId) : null;

                return $action !== null ? Report::STATUS_CLOSED : Report::STATUS_PENDING;
            });
        } catch (UniqueConstraintViolationException) {
            throw new BusinessException(ErrorCode::REPORT_DUPLICATED, '', 409);
        }

        return ['id' => $reportId, 'target_type' => $targetType, 'target_id' => $targetId, 'status' => $status];
    }

    /**
     * 累计有效举报权重并按需处置。调用方已在举报事务与载体级 PG 事务咨询锁内。
     * 返回处置动作（'SHADOW_HIDDEN' / 'FOLDED'），未达阈值或处置器放弃时返回 null。
     */
    private function moderateIfThresholdReached(ReportModerationHandlerInterface $handler, string $targetType, string $targetId): ?string
    {
        $pendingWeight = (int) Report::query()->scopes(['forTarget' => [$targetType, $targetId], 'pending'])->sum('weight');
        if ($pendingWeight < $this->autoModerationThreshold) {
            return null;
        }

        $action = $handler->applyAutoModeration($targetId);
        if ($action === null) {
            // 处置器放弃（如内容已删除）：举报保留有效状态等待人工复核
            return null;
        }

        Report::query()->scopes(['forTarget' => [$targetType, $targetId], 'pending'])->update([
            'status' => Report::STATUS_CLOSED,
            'updated_at' => CarbonImmutable::now()->format('Y-m-d\TH:i:sP'),
        ]);

        DB::afterCommit(static fn () => Event::emit('safety.content_auto_moderated', [
            'target_type' => $targetType,
            'target_id' => $targetId,
            'action' => $action,
        ]));

        return $action;
    }
}
