<?php

declare(strict_types=1);

namespace app\Modules\Safety\Service;

use app\Modules\Safety\Contract\ModerationProviderInterface;
use app\Modules\Safety\DTO\ModerationTask;
use app\Modules\Safety\Model\Report;
use app\support\DbLock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Webman\Event\Event;

/**
 * 异步机审服务：moderation-normal 队列的业务委托（队列消息由 ModerationConsumer 反序列化后传入）。
 *
 * 消费流程：定位载体处置器（仅支持自动处置的载体）→ Provider 判定违规 →
 * 在同一事务内执行处置并把该目标的有效举报结案 → 提交后发布 safety.content_auto_moderated。
 * 队列消息格式非法或载体不支持自动处置时静默丢弃，绝不向上抛异常打断消费循环。
 *
 * 本类无状态（只依赖 TargetRegistry 与 Provider 两类单例），容器装配 singleton；
 * 事务体开头经 DbLock::advisoryXactLock 取载体级 PG 事务咨询锁，与 ReportService 共用同一锁键。
 */
final readonly class ModerationService
{
    public function __construct(
        private TargetRegistry $registry,
        private ModerationProviderInterface $provider,
    ) {
    }

    public function consume(array $data): void
    {
        $targetType = $data['target_type'] ?? null;
        $targetId = $data['target_id'] ?? null;
        // 队列入参自行验证载体 UUID（非法消息静默丢弃）并归一化为小写：
        // 与 HTTP 提交端共用同一载体级咨询锁键（hashtextextended 按字节比较），串行不分裂
        if (!is_string($targetType) || !is_string($targetId) || strlen($targetId) !== 36 || !Uuid::isValid($targetId)) {
            return;
        }
        $targetId = strtolower($targetId);

        $handler = $this->registry->handler($targetType);
        if ($handler === null || !$handler->supportsAutoModeration()) {
            return;
        }

        // 第三方机审是慢 I/O，只允许发生在队列消费进程（无 PG 行锁持有）；判定违规后才进入短事务
        if (!$this->provider->inspect(new ModerationTask($targetType, $targetId))) {
            return;
        }

        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给消费者进程日志。 */
        DB::transaction(function () use ($handler, $targetType, $targetId): void {
            // 与 ReportService 共用同一把载体级 PG 事务咨询锁：异步机审与众包举报并发命中同一目标时
            // 串行执行处置与结案，杜绝重复触发（事务体开头获取，提交或回滚时自动释放）
            DbLock::advisoryXactLock("$targetType:$targetId");

            $action = $handler->applyAutoModeration($targetId);
            if ($action === null) {
                return;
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
        });
    }
}
