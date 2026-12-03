<?php

namespace app\process;

use app\Modules\Can\Service\CanPool;
use app\Modules\Identity\Service\TokenService;
use support\Container;
use support\Log;
use Throwable;
use Workerman\Crontab\Crontab as WorkermanCrontab;

/**
 * 定时任务进程。
 *
 * 计划任务：
 * - 每小时：修剪 Redis 捞罐池 fogport:sea:pool:{sea_id}，每海保留最高 keep_top 分（默认 5000），
 *   并按 updated_at 恢复「近期变更」罐头投影（CanPool::pruneAndRestore，故障只记日志下周期自愈）；
 * - 每天 04:15：直接调用 TokenService::pruneStaleSessions() 清理失效会话（批大小 1000、
 *   吊销保留 7 天、过期保留 1 天、单次最多 50 批，均为 TokenService 内置默认值）；
 * - 每分钟：清理闪聊队列 fogport:flash:queue:{tag} 中超时（>30s）的等待节点（待 Chat 里程碑）。
 *
 * 单活调度假设：本进程为单机部署（count=1）里唯一的 Crontab Worker；同一时间同一库
 * 只有一个调度实例在跑（多机部署时只允许一台启用本进程，PROJECT_SPEC 2.2）。因此
 * 任务自身无需分布式锁；pruneStaleSessions 按批独立提交，重复执行也幂等。
 */
class Crontab
{
    public function onWorkerStart(): void
    {
        $this->registerSessionCleanup();
        $this->registerCanPoolMaintenance();

        // 每分钟清理超时闪聊节点
        new WorkermanCrontab('* * * * *', static function (): void {
            // TODO: ZREMRANGEBYSCORE 移除入队时间早于 now-30s 的节点（待 Chat 闪聊里程碑）
        });
    }

    private function registerSessionCleanup(): void
    {
        new WorkermanCrontab('15 4 * * *', static function (): void {
            try {
                $deleted = TokenService::pruneStaleSessions();
                if ($deleted > 0) {
                    Log::info('session cleanup completed', ['deleted' => $deleted]);
                }
            } catch (Throwable $e) {
                Log::error('session cleanup failed', ['exception' => $e]);
            }
        });
    }

    /** 每小时修剪捞罐池并恢复近期变更（CanPool 内部兜底，故障可观测不打断进程） */
    private function registerCanPoolMaintenance(): void
    {
        new WorkermanCrontab('0 * * * *', static function (): void {
            try {
                $restored = Container::get(CanPool::class)->pruneAndRestore();
                Log::info('can pool maintenance completed', ['restored' => $restored]);
            } catch (Throwable $e) {
                Log::error('can pool maintenance failed', ['exception' => $e]);
            }
        });
    }
}
