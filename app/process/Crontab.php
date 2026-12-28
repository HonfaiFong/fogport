<?php

namespace app\process;

use app\Modules\Can\Facade\CanDeletionFacade;
use app\Modules\Can\Service\CanPool;
use app\Modules\Chat\Facade\ChatDeletionFacade;
use app\Modules\Chat\Service\FlashService;
use app\Modules\Identity\Facade\DeletionFacade;
use app\Modules\Identity\Service\AccountService;
use app\Modules\Identity\Service\TokenService;
use app\Modules\Media\Service\MediaService;
use app\Modules\Notification\Facade\InboxFacade;
use support\Container;
use support\Log;
use Throwable;
use Workerman\Crontab\Crontab as WorkermanCrontab;

/**
 * 定时任务进程。
 *
 * 计划任务：
 * - 每小时：逐海先按 updated_at 恢复近期变更投影，再修剪保留最高 keep_top 分（默认 5000）；
 *   按海隔离失败并由 Crontab 汇总区分成功 / 部分失败 / 失败（默认恢复窗口 120 分钟；
 *   超窗变更或候选池丢失用 php webman can:rebuild-pool [--sea=ID] 重跑）；
 * - 每天 04:15：直接调用 TokenService::pruneStaleSessions() 清理失效会话（批大小 1000、
 *   吊销保留 7 天、过期保留 1 天、单次最多 50 批，均为 TokenService 内置默认值）。
 *
 * 单活调度假设：本进程为单机部署（count=1）里唯一的 Crontab Worker；同一时间同一库
 * 只有一个调度实例在跑（多机部署时只允许一台启用本进程，PROJECT_SPEC 2.2）。因此
 * 任务自身无需分布式锁；pruneStaleSessions 按批独立提交，重复执行也幂等。
 */
class Crontab
{
    public function onWorkerStart(): void
    {
        new WorkermanCrontab('* * * * *', static function (): void {
            try {
                MediaService::sweep();
            } catch (Throwable $e) {
                Log::error('媒体巡检失败', ['exception' => $e::class]);
            }
            Container::get(AccountService::class)->finalizeDue();
            foreach (DeletionFacade::pending() as $id) {
                try {
                    CanDeletionFacade::purge($id);
                    Container::get(ChatDeletionFacade::class)->purge($id);
                    InboxFacade::purge($id);
                    DeletionFacade::complete($id);
                } catch (Throwable $e) {
                    DeletionFacade::retry($id, $e);
                }
            }
            try {
                CanDeletionFacade::flushRemovals();
            } catch (Throwable $e) {
                Log::error('捞罐池移除待重试', ['exception' => $e::class]);
            }
        });
        new WorkermanCrontab('*/2 * * * * *', static function (): void {
            try {
                Container::get(FlashService::class)->sweep();
            } catch (Throwable $e) {
                Log::error('闪聊巡检失败', ['exception' => $e::class]);
            }
        });
        $this->registerSessionCleanup();
        $this->registerCanPoolMaintenance();
    }

    private function registerSessionCleanup(): void
    {
        new WorkermanCrontab('15 4 * * *', static function (): void {
            self::runSessionCleanup();
        });
    }

    /** 清理失效会话，异常日志仅记脱敏类名避免泄露连接或凭据原文 */
    public static function runSessionCleanup(?callable $prune = null): ?int
    {
        try {
            $deleted = $prune !== null ? (int) $prune() : TokenService::pruneStaleSessions();
            if ($deleted > 0) {
                Log::info('session cleanup completed', ['deleted' => $deleted]);
            }

            return $deleted;
        } catch (Throwable $e) {
            Log::error('session cleanup failed', ['exception' => $e::class]);

            return null;
        }
    }

    /** 每小时逐海先恢复再修剪捞罐池，按汇总区分成功 / 部分失败 / 失败（日志仅记海 ID、阶段与脱敏异常类别） */
    private function registerCanPoolMaintenance(): void
    {
        new WorkermanCrontab('0 * * * *', static function (): void {
            self::runCanPoolMaintenance();
        });
    }

    /**
     * @return array{
     *     status: 'success'|'partial_failure'|'failed',
     *     total_seas: int,
     *     succeeded: int,
     *     failed: int,
     *     restored: int,
     *     failures: list<array{sea_id: int|null, stage: string, exception: class-string}>
     * }
     */
    public static function runCanPoolMaintenance(): array
    {
        try {
            $summary = Container::get(CanPool::class)->pruneAndRestoreWithSummary();
        } catch (Throwable $e) {
            $summary = [
                'status' => 'failed',
                'total_seas' => 0,
                'succeeded' => 0,
                'failed' => 1,
                'restored' => 0,
                'failures' => [['sea_id' => null, 'stage' => 'bootstrap', 'exception' => $e::class]],
            ];
            Log::error('can pool maintenance failed', $summary);

            return $summary;
        }

        match ($summary['status']) {
            'success' => Log::info('can pool maintenance completed', $summary),
            'partial_failure' => Log::warning('can pool maintenance partially failed', $summary),
            'failed' => Log::error('can pool maintenance failed', $summary),
        };

        return $summary;
    }
}
