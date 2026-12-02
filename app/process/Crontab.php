<?php

namespace app\process;

use app\Modules\Identity\Service\SessionCleanupService;
use support\Log;
use support\Redis;
use Throwable;
use Workerman\Crontab\Crontab as WorkermanCrontab;

/**
 * 定时任务进程。
 *
 * 计划任务（后续在此实现）：
 * - 每小时：修剪 Redis 捞罐池 fogport:sea:pool:{sea_id}，每个情绪海仅保留最新 5000 条；
 * - 每分钟：清理闪聊队列 fogport:flash:queue:{tag} 中超时（>30s）的等待节点。
 */
class Crontab
{
    public function onWorkerStart(): void
    {
        $this->registerSessionCleanup();

        // 每小时修剪捞罐池
        new WorkermanCrontab('0 * * * *', static function (): void {
            // TODO: ZREMRANGEBYRANK 保留头部 5000 条
        });

        // 每分钟清理超时闪聊节点
        new WorkermanCrontab('* * * * *', static function (): void {
            // TODO: ZREMRANGEBYSCORE 移除入队时间早于 now-30s 的节点
        });
    }

    private function registerSessionCleanup(): void
    {
        new WorkermanCrontab('15 4 * * *', static function (): void {
            try {
                $deleted = SessionCleanupService::run(Redis::connection());
                if ($deleted > 0) {
                    Log::info('session cleanup completed', ['deleted' => $deleted]);
                }
            } catch (Throwable $e) {
                Log::error('session cleanup failed', ['exception' => $e]);
            }
        });
    }
}
