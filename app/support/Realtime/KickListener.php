<?php

declare(strict_types=1);

namespace app\support\Realtime;

use support\Container;
use support\Log;
use Throwable;

final class KickListener
{
    public function handle(array $event): void
    {
        ['user_id' => $userId, 'sid' => $sessionId, 'reason' => $reason] = $event;

        try {
            $pusher = Container::get(RealtimePusher::class);
            if ($sessionId === null) {
                $pusher->kickUser($userId, $reason);
            } else {
                $pusher->kickSession($userId, $sessionId, $reason);
            }
        } catch (Throwable $e) {
            try {
                Log::warning('WebSocket 实时踢线发布失败', ['reason' => $reason, 'exception' => $e::class]);
            } catch (Throwable) {
                error_log('WebSocket 实时踢线发布失败');
            }
        }
    }
}
