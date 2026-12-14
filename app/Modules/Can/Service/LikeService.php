<?php

declare(strict_types=1);

namespace app\Modules\Can\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Can\Model\Can;
use app\Modules\Can\Model\CanLike;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;
use Webman\Event\Event;

/**
 * 共鸣（点赞）：零压力轻互动——不建帖内身份、不出站身份信息，幂等 204。
 *
 * 并发约定：写路径经 CanService::lockVisibleCan（与详情 / 评论 / Safety 解析同一套持锁判定）
 * 锁父罐复核可见性；插入用 insertOrIgnore（ON CONFLICT DO NOTHING，不在事务内吞唯一冲突异常——
 * PG 事务一旦出错即 aborted，继续执行会 25P02）；like_count 只在 affected 行真实变化时精确 ±1
 * （CHECK 非负兜底，不做 max(0,…) 掩盖不一致），重复点赞 / 重复取消幂等零计数。
 * 本服务无状态（不持连接），容器装配 singleton。
 */
final readonly class LikeService
{
    public function __construct(private CanService $cans)
    {
    }

    /**
     * 点赞（幂等）：可见才可赞；已点过则静默成功，计数不重复增加。
     *
     * @throws BusinessException 罐头不可见 404 CAN_NOT_FOUND
     * @throws Throwable 事务底层异常（Illuminate 事务回滚后经全局异常处理器传播）
     */
    public function like(string $userId, string $canId): void
    {
        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        DB::transaction(function () use ($userId, $canId): void {
            $can = $this->lockAccessibleCan($canId, $userId);

            // ON CONFLICT DO NOTHING：不抛唯一冲突异常（避免 PG 事务进入 aborted 态），affected 判幂等；
            // insertOrIgnore 走 Query Builder，显式按模型 $dateFormat 写入带时区偏移与微秒的 TIMESTAMPTZ
            $inserted = CanLike::query()->insertOrIgnore([
                'can_id' => $can->id,
                'user_id' => $userId,
                'created_at' => (new CanLike)->fromDateTime(CarbonImmutable::now()),
            ]);
            if ($inserted === 0) {
                return;
            }

            $can->like_count += 1;
            $can->save();

            // 仅首次有效新增且非自赞时在最外层事务提交后发出共鸣事件（只捕获规范化标量）
            $actorId = strtolower($userId);
            $recipientId = strtolower($can->author_user_id);
            if ($recipientId !== $actorId) {
                $eventPayload = [
                    'recipient_id' => $recipientId,
                    'can_id' => strtolower($can->id),
                    'actor_id' => $actorId,
                ];
                DB::afterCommit(static function () use ($eventPayload): void {
                    Event::emit('can.liked', $eventPayload);
                });
            }
        });
    }

    /**
     * 取消共鸣（幂等）：无共鸣记录时静默成功；真实删行时精确 -1（CHECK 非负兜底，不掩盖不一致）。
     *
     * @throws BusinessException 罐头不可见 404 CAN_NOT_FOUND
     * @throws Throwable 事务底层异常（见下方 nox，经全局异常处理器传播）
     * @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器传播底层异常。
     */
    public function unlike(string $userId, string $canId): void
    {
        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        DB::transaction(function () use ($userId, $canId): void {
            $can = $this->lockAccessibleCan($canId, $userId);
            $deleted = CanLike::query()->scopes(['ofCan' => [$can->id]])->where('user_id', $userId)->delete();
            if ($deleted === 0) {
                return;
            }

            $can->like_count -= 1;
            $can->save();
        });
    }

    /** 父罐可见性：与详情 / 评论 / Safety 解析共享同一持锁判定；不可见 404 */
    private function lockAccessibleCan(string $canId, string $userId): Can
    {
        return $this->cans->lockVisibleCan($canId, $userId)
            ?? throw new BusinessException(ErrorCode::CAN_NOT_FOUND, '罐头不存在', 404);
    }
}
