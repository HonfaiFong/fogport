<?php

declare(strict_types=1);

namespace app\Modules\Safety\Listener;

use app\Modules\Safety\Service\BlockService;
use support\Container;
use support\Log;
use Throwable;

/**
 * 账号注销后清理双向拉黑关系（监听 identity.user_deleted，提交后发布）。
 *
 * 监听器实例在进程内复用，严禁把带连接的服务缓存进属性：
 * 每次事件现场经容器解析（BlockService 是请求级 bind，按次取连接）。
 * 清理失败只记 warning，不影响注销事务结果（事件在提交后执行）。
 */
final class CleanupBlocksOnUserDeleted
{
    public function handle(array $event): void
    {
        $userId = $event['user_id'] ?? null;
        if (!is_string($userId) || $userId === '') {
            return;
        }

        try {
            Container::get(BlockService::class)->cleanupForDeletedUser($userId);
        } catch (Throwable $e) {
            try {
                Log::warning('注销清理双向拉黑失败', ['user_id' => $userId, 'exception' => $e::class]);
            } catch (Throwable) {
                error_log('注销清理双向拉黑失败');
            }
        }
    }
}
