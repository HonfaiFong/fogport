<?php

declare(strict_types=1);

namespace app\Modules\Notification\Service;

use app\Modules\Chat\Facade\ChatPushFacade;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use app\Modules\Identity\Facade\PushDeviceFacade;
use app\support\Realtime\Presence;
use JsonException;
use RuntimeException;
use support\Log;
use Throwable;
use Webman\RedisQueue\Redis;

final readonly class PushDispatchService
{
    public function __construct(
        private IdentityFacadeInterface $identity,
        private ChatPushFacade $chat,
        private NotificationService $notifications,
    ) {
    }

    public static function enqueue(array $event): void
    {
        if (!config('offline_push.enabled') || !config('process.consumer_fast.enable')) {
            return;
        }
        try {
            if (Redis::send('push-high', $event) === false) {
                Log::warning('离线推送任务入队失败');
            }
        } catch (Throwable $e) {
            Log::warning('离线推送入队异常', ['exception' => $e::class]);
        }
    }

    /** @throws JsonException */
    public function dispatch(string $kind, string $id, ?string $target = null): void
    {
        if (!config('offline_push.enabled')) {
            return;
        }
        $user = match ($kind) {
            'chat' => $this->chat->recipient($id),
            'notification' => $this->notifications->pushRecipient($id),
        };
        if (!$user || !$this->identity->isUserActive($user) || PushDeviceFacade::hasActiveSession($user, Presence::sessions($user))) {
            return;
        }
        $endpoint = config('offline_push.endpoint');
        $token = config('offline_push.token');
        if (!is_string($endpoint) || !filter_var($endpoint, FILTER_VALIDATE_URL)
            || parse_url($endpoint, PHP_URL_SCHEME) !== 'https'
            || !is_string($token) || $token === '' || preg_match('/[\r\n]/', $token)) {
            throw new RuntimeException('离线推送网关配置无效');
        }
        foreach ($this->identity->getPushDevices($user) as $device) {
            $key = hash('sha256', json_encode([$kind, $id, $user, $device['vendor'], $device['device_id'], $device['push_token']], JSON_THROW_ON_ERROR));
            if ($target === null) {
                if (Redis::send('push-high', ['kind' => $kind, 'id' => $id, 'target' => $key]) === false) {
                    throw new RuntimeException('设备任务入队失败');
                }
                continue;
            }
            if (!hash_equals($key, $target)) {
                continue;
            }
            $curl = curl_init($endpoint);
            curl_setopt_array($curl, [
                CURLOPT_CONNECTTIMEOUT_MS => 1000, CURLOPT_TIMEOUT_MS => 3000,
                CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', "Authorization: Bearer $token", "Idempotency-Key: $key"],
                CURLOPT_POSTFIELDS => json_encode([
                    'vendor' => $device['vendor'], 'token' => $device['push_token'],
                    'body' => $kind === 'chat' ? '你有一条新消息' : '你有一条新互动',
                ], JSON_THROW_ON_ERROR),
            ]);
            $raw = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $result = is_string($raw) ? json_decode($raw, true) : null;
            if (in_array($status, [400, 410], true) && ($result['code'] ?? null) === 'INVALID_TOKEN') {
                PushDeviceFacade::remove($user, $device);

                return;
            }
            if ($status < 200 || $status >= 300 || ($result['accepted'] ?? false) !== true) {
                throw new RuntimeException("离线推送未确认，HTTP $status");
            }
        }
    }
}
