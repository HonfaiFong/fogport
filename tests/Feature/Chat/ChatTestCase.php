<?php

declare(strict_types=1);

namespace tests\Feature\Chat;

use app\Modules\Can\Facade\CanChatFacade;
use app\Modules\Can\Facade\CanChatFacadeInterface;
use app\Modules\Can\Service\CanPool;
use app\Modules\Can\Service\CanService;
use app\Modules\Safety\Facade\SafetyFacade;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use app\Modules\Safety\Service\DeviceFingerprintService;
use app\Modules\Safety\Service\SensitiveWordFilter;
use app\Modules\Chat\Service\ChatRealtimeService;
use app\Modules\Chat\Service\ConversationService;
use app\Modules\Chat\Service\MessageService;
use app\Modules\Identity\Service\PersonaService;
use app\Modules\Safety\Service\BlockService;
use app\Modules\Safety\Service\TargetRegistry;
use Illuminate\Support\Facades\DB;
use tests\Feature\Can\CanTestCase;
use tests\Support\HttpKernel;
use tests\Support\IdentityTestApp;

/**
 * Chat 集成测试基类：真实 PostgreSQL + Redis（CanTestCase 的 IDENTITY_TEST_* 门控与
 * HTTP 边界），接口用例走 HttpKernel 的真实路由 / 中间件 / 控制器栈。
 */
abstract class ChatTestCase extends CanTestCase
{
    protected PersonaService $personas;

    protected BlockService $blocks;

    protected ConversationService $conversations;

    protected MessageService $messages;

    protected function setUp(): void
    {
        parent::setUp();
        $services = IdentityTestApp::services();
        $safety = $this->safetyFacade();
        $canChat = $this->canChatFacade();
        $this->personas = $services['personas'];
        $this->blocks = new BlockService(new TargetRegistry([]));
        $this->conversations = new ConversationService($services['facade'], $safety, $canChat);
        $this->messages = new MessageService($services['facade'], $safety, $this->conversations);
        // 队列插件键不随 TRUNCATE 清理：每个用例自清，防跨用例串扰
        IdentityTestApp::redis()->command('del', ['{redis-queue}-waiting' . ChatRealtimeService::QUEUE]);
    }

    /**
     * 在下一条包含 $needle 的 SQL 执行前触发一次 $action（确定性查询边界，复现读序错位 /
     * 事件交错）。单次 armed 回调：先解除 armed 再执行动作，动作自身触发的查询不会重入。
     * 钩子留在连接上但已失效；注册方用例结束时以 DB::purge() 释放该连接
     * （连接实例整个丢弃，生产代码与其他用例的连接流程不受影响）。
     */
    protected function onQueryContaining(string $needle, callable $action): void
    {
        $armed = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$armed, $needle, $action): void {
            if (!$armed || !str_contains($sql, $needle)) {
                return;
            }
            $armed = false;
            $action($sql);
        });
    }

    /** 与组合根同构的 Safety 门面（测试内直连，绕开容器以贴近既有测试风格） */
    protected function safetyFacade(): SafetyFacadeInterface
    {
        return new SafetyFacade(
            $this->blocks,
            SensitiveWordFilter::fromConfig(config('safety.sensitive_words')),
            new DeviceFingerprintService(HttpKernel::FINGERPRINT_SECRET),
        );
    }

    protected function canChatFacade(): CanChatFacadeInterface
    {
        return new CanChatFacade(
            new CanService(
                IdentityTestApp::services()['facade'],
                $this->safetyFacade(),
                new CanPool(
                    IdentityTestApp::services()['facade'],
                    $this->safetyFacade(),
                    200,
                    3,
                    604800,
                    5000,
                    120,
                ),
                HttpKernel::SCOPED_TOKEN_SECRET,
            ),
        );
    }

    /** 从内容发起会话（默认 REAL），返回响应 data 与状态码 */
    protected function createConversationViaHttp(array $me, string $sourceType, string $sourceId, array $overrides = [], int $expectStatus = 201): array
    {
        return $this->postRaw($me, '/v1/conversations/from-content', array_merge([
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'my_identity_mode' => 'REAL',
        ], $overrides), $expectStatus);
    }

    /** 发送文本消息，返回响应 data */
    protected function sendViaHttp(array $me, string $conversationId, array $overrides = [], int $expectStatus = 201): array
    {
        return $this->postRaw($me, "/v1/conversations/$conversationId/messages", array_merge([
            'client_msg_id' => 'cmid-' . bin2hex(random_bytes(8)),
            'msg_type' => 'TEXT',
            'body' => ['text' => '一条测试消息'],
        ], $overrides), $expectStatus);
    }

    /** 请求体为 {} 的 POST（reveal 等空对象端点），返回响应 data */
    protected function postEmptyObject(array $me, string $path, int $expectStatus = 200): array
    {
        $response = $this->kernel()->request('POST', $path, [
            'token' => $me['token'],
            'remoteIp' => '198.18.99.7',
            'rawBody' => '{}',
            'contentType' => 'application/json',
        ]);
        $this->assertSame($expectStatus, $response->status(), $response->rawBody());

        return $response->json()['data'] ?? [];
    }

    /** GET 请求，返回响应 data */
    protected function getJson(array $me, string $path, int $expectStatus = 200): array
    {
        $response = $this->kernel()->request('GET', $path, ['token' => $me['token']]);
        $this->assertSame($expectStatus, $response->status(), $response->rawBody());

        return $response->json()['data'];
    }

    /** POST 的原始形态（保留状态码与完整 data 的用例用） */
    protected function postRaw(array $me, string $path, array $payload, int $expectStatus): array
    {
        $response = $this->kernel()->request('POST', $path, [
            'token' => $me['token'],
            'remoteIp' => '198.18.99.7',
            'json' => $payload,
        ]);
        $this->assertSame($expectStatus, $response->status(), $response->rawBody());

        return $response->json()['data'];
    }

    /** 清掉一批用户某场景的 chat 限流桶 */
    protected function flushChatRateLimits(array $userIds, string $scene = 'create'): void
    {
        $keys = array_map(static fn (string $userId): string => "rl:sliding:chat:$scene:user:$userId", $userIds);
        IdentityTestApp::redis()->command('del', $keys);
    }

    /** 走真实 HTTP 为用户创建一个分身，返回分身视图 */
    protected function createPersonaViaHttp(array $me, string $aliasName = '雾中分身'): array
    {
        return $this->postRaw($me, '/v1/personas', [
            'alias_name' => $aliasName,
            'avatar_code' => 'av-1',
            'mood_tag' => '迷茫',
        ], 201);
    }

    /** 读取 chat-realtime 等待队列里的全部任务载荷 */
    protected function queuedRealtimeJobs(): array
    {
        $raw = IdentityTestApp::redis()->command('lrange', ['{redis-queue}-waiting' . ChatRealtimeService::QUEUE, 0, -1]);

        return array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            $raw,
        );
    }

    /** 清掉队列插件键（WS 关闭等不投递的用例断言零积压用） */
    protected function flushRealtimeQueue(): void
    {
        IdentityTestApp::redis()->command('del', ['{redis-queue}-waiting' . ChatRealtimeService::QUEUE]);
    }

    /** 走完整会话创建 → 双方各发一条消息的样板，返回会话与双方视图 */
    protected function makeConversation(array $overrides = []): array
    {
        $this->makeSea(1);
        $author = $this->makeCanUser();
        $initiator = $this->makeCanUser();
        $can = $this->createCanViaHttp($author, $overrides);
        $conversation = $this->createConversationViaHttp($initiator, 'CAN', $can['id']);

        return ['author' => $author, 'initiator' => $initiator, 'can' => $can, 'conversation' => $conversation];
    }

    /** 作者以分身发罐的会话样板：作者成员为未亮相 PERSONA（供亮相状态机类用例） */
    protected function makePersonaConversation(): array
    {
        $this->makeSea(1);
        $author = $this->makeCanUser();
        $persona = $this->personas->create($author['id'], '雾中分身', 'av-1', '迷茫');
        $can = $this->createCanViaHttp($author, ['identity_mode' => 'PERSONA', 'persona_id' => $persona['id']]);
        $initiator = $this->makeCanUser();
        $conversation = $this->createConversationViaHttp($initiator, 'CAN', $can['id']);

        return [
            'author' => $author, 'initiator' => $initiator, 'can' => $can,
            'conversation' => $conversation, 'persona' => $persona,
        ];
    }

    /** 直接把用户置为注销（identity.user_deleted 的落库终态） */
    protected function deleteUserRow(string $userId): void
    {
        DB::table('users')->where('id', $userId)->delete();
    }
}
