<?php

/**
 * 举报并发测试的工作进程：独立连接 PostgreSQL / Redis，提交一个举报并输出一行 JSON。
 *
 * 由 ReportTest 通过 proc_open 并行拉起；输入来自环境变量 SAFETY_WORKER_INPUT（JSON）。
 * 所有进程先等到 SAFETY_WORKER_START_AT（Unix 微秒时间戳）再动手，保证真正同时竞争
 * 同一把载体级 PG 事务咨询锁（DbLock::advisoryXactLock，事务结束自动释放）。处置器每次被调用
 * 都向 SAFETY_WORKER_MARK_FILE 追加一行，父进程据此断言多进程下自动处置精确触发一次。
 */

declare(strict_types=1);

require dirname(__DIR__, 4) . '/vendor/autoload.php';

use app\exception\BusinessException;
use app\Modules\Safety\Contract\ReportModerationHandlerInterface;
use app\Modules\Safety\Contract\TargetResolverInterface;
use app\Modules\Safety\DTO\ResolvedTarget;
use app\Modules\Safety\Service\ReportService;
use app\Modules\Safety\Service\TargetRegistry;
use tests\Support\IdentityTestApp;

IdentityTestApp::boot();
$services = IdentityTestApp::services();

$input = json_decode((string) getenv('SAFETY_WORKER_INPUT'), true, 512, JSON_THROW_ON_ERROR);
$markFile = (string) getenv('SAFETY_WORKER_MARK_FILE');
$startAt = (float) getenv('SAFETY_WORKER_START_AT');
while (microtime(true) < $startAt) {
    usleep(1000);
}

// 进程内的 CAN 桩：只解析当前测试目标（targetId → 底层真实用户）。
// 键按小写登记：模拟 PostgreSQL 对 UUID 不区分大小写的匹配（ReportService 已把入参归一化为小写）
$targets = [strtolower($input['target_id']) => $input['target_user_id']];
$registry = new TargetRegistry(
    ['CAN' => new readonly class($targets) implements TargetResolverInterface {
        public function __construct(private array $targets)
        {
        }

        public function resolve(string $targetId, string $actorUserId): ?ResolvedTarget
        {
            $owner = $this->targets[$targetId] ?? null;

            return $owner === null ? null : new ResolvedTarget($owner, 'CAN', $targetId, '并发测试罐头');
        }
    }],
    ['CAN' => new readonly class($markFile) implements ReportModerationHandlerInterface {
        public function __construct(private string $markFile)
        {
        }

        public function supportsAutoModeration(): bool
        {
            return true;
        }

        public function applyAutoModeration(string $targetId): ?string
        {
            file_put_contents($this->markFile, $targetId . "\n", FILE_APPEND | LOCK_EX);

            return 'SHADOW_HIDDEN';
        }
    }],
);

try {
    $result = (new ReportService($registry, $services['facade'], 100))
        ->submit($input['reporter_id'], 'CAN', $input['target_id'], 'YP');
    $output = ['ok' => true, 'result' => $result];
} catch (BusinessException $e) {
    $output = ['ok' => false, 'code' => $e->getCode()];
} catch (Throwable $e) {
    $output = ['ok' => false, 'error' => $e::class, 'message' => $e->getMessage()];
}

/** @noinspection PhpUnhandledExceptionInspection 编码失败应使测试工作进程失败。 */
echo json_encode($output, JSON_THROW_ON_ERROR), "\n";
