<?php

declare(strict_types=1);

namespace app\Modules\Chat\Listener;

use app\Modules\Chat\Model\Conversation;
use app\Modules\Chat\Model\ConversationMember;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use Illuminate\Support\Facades\DB;
use support\Container;
use support\Log;
use Throwable;

/**
 * 拉黑关系 → 会话状态同步（监听 safety.user_blocked / safety.user_unblocked，
 * 两个事件进入同一处理器；Safety 在 DB::afterCommit 发布）。
 *
 * 交错一致性：两个方向的事件只可能乱序到达，靠「锁内据当前真值计算目标状态」收敛——
 * 处理器开短事务先取 Chat 与 Safety 共用的用户对咨询锁，锁内读双向拉黑真值算出目标状态
 * （仍有任一方向拉黑 → CLOSED_BY_BLOCK，否则 ACTIVE），随后一条条件 UPDATE 只翻状态不符的行。
 * 用户对锁把「读真值 → 写状态」变成临界区：并发的拉黑 / 解除拉黑事务必然排在它之前或之后，
 * 旧 close 读到已拉黑、真实解除在其读与写之间提交的交错被锁串行化，最终状态与当前关系一致
 * （陈旧事件重放同样按当前真值收敛为无操作）。授权仍查 Safety PG 真值，不读 user_blocks 表、
 * 不依赖可能滞后的 status 镜像。
 *
 * 数据库内按双方成员约束（本人成员域 whereIn 子查询 + 对端成员 whereExists），不加载会话 ID、
 * 不在 PHP 求交、不加索引；两条成员子查询均为 user_id 等值 + conversation_id 关联的形态，
 * 与 (user_id, conversation_id) 成员索引匹配（实际访问路径由 PG 计划器选择）。
 * 条件 UPDATE 自身持会话行锁，位于用户对锁之后（锁顺序：用户对 → 会话）。
 * 监听器实例在进程内复用，每次事件现场经容器解析 Facade；失败只记 warning（事务外），
 * 不影响拉黑事务结果；不引入补偿机制。
 */
final class SyncConversationStatusOnBlockRelation
{
    public function handle(array $event): void
    {
        $blocker = strtolower((string) ($event['blocker_user_id'] ?? ''));
        $blocked = strtolower((string) ($event['blocked_user_id'] ?? ''));
        if ($blocker === '' || $blocked === '' || $blocker === $blocked) {
            return;
        }

        try {
            /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
            DB::transaction(static function () use ($blocker, $blocked): void {
                $safety = Container::get(SafetyFacadeInterface::class);
                $safety->lockUserPair($blocker, $blocked);
                $targetStatus = $safety->isMutuallyBlocked($blocker, $blocked)
                    ? Conversation::STATUS_CLOSED_BY_BLOCK
                    : Conversation::STATUS_ACTIVE;

                // 同时包含双方成员的会话：本人成员域 whereIn 子查询 + 对端成员 whereExists（库内约束）
                Conversation::query()
                    ->whereIn('id', ConversationMember::query()->ofUser($blocker)->select('conversation_id'))
                    ->whereExists(static fn ($peer) => $peer
                        ->from('conversation_members as pair_member')
                        ->whereColumn('pair_member.conversation_id', 'conversations.id')
                        ->where('pair_member.user_id', $blocked))
                    ->where('status', '!=', $targetStatus)
                    ->update(['status' => $targetStatus]);
            });
        } catch (Throwable $e) {
            try {
                Log::warning('拉黑关系同步会话状态失败', ['exception' => $e::class]);
            } catch (Throwable) {
                error_log('拉黑关系同步会话状态失败');
            }
        }
    }
}
