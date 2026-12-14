<?php

declare(strict_types=1);

namespace tests\Feature\Notification;

use app\Modules\Notification\Service\NotificationRealtimeService;
use tests\Feature\Can\CanTestCase;
use tests\Support\HttpResponse;
use tests\Support\IdentityTestApp;
use Throwable;

/**
 * Notification 集成测试基类：真实 PostgreSQL + Redis（CanTestCase 的 IDENTITY_TEST_* 门控与
 * HttpKernel 真实路由 / 中间件 / 事件总线 / 控制器栈）。
 */
abstract class NotificationTestCase extends CanTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->flushNotificationQueue();
    }

    /** 走真实 HTTP 发表评论（默认 REAL），返回评论视图 */
    protected function commentViaHttp(array $user, string $canId, array $overrides = [], int $expectStatus = 201): array
    {
        return $this->postJson($user, "/v1/cans/$canId/comments", array_merge([
            'content' => '测试评论内容',
            'identity_mode' => 'REAL',
        ], $overrides), $expectStatus);
    }

    /** 走真实 HTTP 点赞 */
    protected function likeViaHttp(array $user, string $canId, int $expectStatus = 204): void
    {
        $response = $this->kernel()->request('POST', "/v1/cans/$canId/like", [
            'token' => $user['token'],
            'remoteIp' => '198.18.99.7',
        ]);
        $this->assertSame($expectStatus, $response->status(), $response->rawBody());
    }

    /** 走真实 HTTP 取消点赞 */
    protected function unlikeViaHttp(array $user, string $canId, int $expectStatus = 204): void
    {
        $response = $this->kernel()->request('DELETE', "/v1/cans/$canId/like", [
            'token' => $user['token'],
            'remoteIp' => '198.18.99.7',
        ]);
        $this->assertSame($expectStatus, $response->status(), $response->rawBody());
    }

    /** 走真实 HTTP 获取通知列表 */
    protected function listNotificationsViaHttp(array $user, string $query = '', int $expectStatus = 200): array
    {
        $path = '/v1/notifications' . ($query !== '' ? "?$query" : '');
        $response = $this->kernel()->request('GET', $path, ['token' => $user['token']]);
        $this->assertSame($expectStatus, $response->status(), $response->rawBody());

        return $response->json()['data'];
    }

    /** 走真实 HTTP 获取未读计数 */
    protected function unreadCountViaHttp(array $user, int $expectStatus = 200): array
    {
        $response = $this->kernel()->request('GET', '/v1/notifications/unread-count', ['token' => $user['token']]);
        $this->assertSame($expectStatus, $response->status(), $response->rawBody());

        return $response->json()['data'];
    }

    /** 走真实 HTTP 单条/批量已读 */
    protected function markReadViaHttp(array $user, array $ids, int $expectStatus = 200): HttpResponse
    {
        $response = $this->kernel()->request('POST', '/v1/notifications/read', [
            'token' => $user['token'],
            'remoteIp' => '198.18.99.7',
            'json' => ['ids' => $ids],
        ]);
        $this->assertSame($expectStatus, $response->status(), $response->rawBody());

        return $response;
    }

    /** 走真实 HTTP 全部已读 */
    protected function markAllReadViaHttp(array $user, int $expectStatus = 200): HttpResponse
    {
        $response = $this->kernel()->request('POST', '/v1/notifications/read-all', [
            'token' => $user['token'],
            'remoteIp' => '198.18.99.7',
            'rawBody' => '{}',
            'contentType' => 'application/json',
        ]);
        $this->assertSame($expectStatus, $response->status(), $response->rawBody());

        return $response;
    }

    /** 读取 notification-realtime 等待队列里的全部任务载荷 */
    protected function queuedNotificationJobs(): array
    {
        $raw = IdentityTestApp::redis()->command('lrange', ['{redis-queue}-waiting' . NotificationRealtimeService::QUEUE, 0, -1]);

        return array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            $raw,
        );
    }

    /** 清理 notification-realtime 等待队列键 */
    protected function flushNotificationQueue(): void
    {
        IdentityTestApp::redis()->command('del', ['{redis-queue}-waiting' . NotificationRealtimeService::QUEUE]);
    }

    /** @throws Throwable */
    protected function getRawResponse(array $user, string $path): HttpResponse
    {
        return $this->kernel()->request('GET', $path, ['token' => $user['token']]);
    }
}
