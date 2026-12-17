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
use app\support\Realtime\RealtimePusher;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use JsonException;
use ReflectionProperty;
use RuntimeException;
use tests\Feature\Can\CanTestCase;
use tests\Support\HttpKernel;
use tests\Support\IdentityTestApp;
use Webman\Config;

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

    protected ChatRealtimeService $realtime;

    /** 首次切换前保存的原始 chat.recall_enabled（tearDown 按原值恢复，绝不硬编码 false） */
    private static ?bool $originalRecallEnabled = null;

    protected function setUp(): void
    {
        parent::setUp();
        $services = IdentityTestApp::services();
        $safety = $this->safetyFacade();
        $canChat = $this->canChatFacade();
        $this->personas = $services['personas'];
        $this->blocks = new BlockService(new TargetRegistry([]));
        $this->realtime = new ChatRealtimeService(new RealtimePusher(), $safety, $services['facade']);
        $this->conversations = new ConversationService($services['facade'], $safety, $canChat, $this->realtime);
        // 撤回写开关生产默认 false（config/chat.php）：Chat 套件在此显式开启（服务层样例与
        // HTTP 容器路径各一份），开关关闭态的契约由 MessageRecallTest 专项用例覆盖
        $this->messages = new MessageService(
            $services['facade'],
            $safety,
            $this->conversations,
            $this->realtime,
            config('chat.recall_window_seconds'),
            true,
        );
        self::setHttpRecallEnabled(true);
        // 队列插件键不随 TRUNCATE 清理：每个用例自清，防跨用例串扰
        IdentityTestApp::redis()->command('del', ['{redis-queue}-waiting' . ChatRealtimeService::QUEUE]);
    }

    /**
     * 切换 HTTP 容器路径的撤回写开关：直接改 Webman\Config 的运行时值并重建 MessageService
     * 容器单例（组合根闭包在解析期读取 config）。服务层样例不经此路径（setUp 已显式传 true）。
     * 首次改动前严格校验当前值：缺失或非 bool 一律明确失败且不触碰原配置（静默改 false 会
     * 掩盖配置错误且无法如实恢复），合法 true / false 原样保存；tearDown 无论用例成败都按
     * 原值恢复（不硬编码 false）。恢复调用在改动前同样通过该校验（我们维护的值恒为布尔）。
     */
    protected static function setHttpRecallEnabled(bool $enabled): void
    {
        $configProp = new ReflectionProperty(Config::class, 'config');
        $flatCacheProp = new ReflectionProperty(Config::class, 'flatCache');
        /** @var array<string, mixed> $config */
        $config = $configProp->getValue();
        $current = $config['chat']['recall_enabled'] ?? null;
        if (!is_bool($current)) {
            throw new RuntimeException('chat.recall_enabled 配置缺失或非法（必须是布尔值）：拒绝在原值不可信时改动全局配置');
        }
        self::$originalRecallEnabled ??= $current;
        $config['chat']['recall_enabled'] = $enabled;
        $configProp->setValue(null, $config);
        $flatCacheProp->setValue(null, []);
        Container::getInstance()->forgetInstance(MessageService::class);
    }

    /** 跨用例不污染：用例结束（含失败）恢复原始撤回开关并清除 flatCache 与容器单例 */
    protected function tearDown(): void
    {
        if (self::$originalRecallEnabled !== null) {
            self::setHttpRecallEnabled(self::$originalRecallEnabled);
            self::$originalRecallEnabled = null;
        }
        IdentityTestApp::redis()->command('del', ['{redis-queue}-waiting' . ChatRealtimeService::QUEUE]);
        foreach ($this->markerFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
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

    /** PATCH /conversations/{id}/preferences 的便捷封装（严格布尔载荷），返回 data */
    protected function patchPreferences(array $me, string $conversationId, array $payload, int $expectStatus = 200): array
    {
        $response = $this->kernel()->request('PATCH', "/v1/conversations/$conversationId/preferences", [
            'token' => $me['token'],
            'remoteIp' => '198.18.99.7',
            'json' => $payload,
        ]);
        $this->assertSame($expectStatus, $response->status(), $response->rawBody());

        return $response->json()['data'] ?? [];
    }

    /** 直接把用户置为注销（identity.user_deleted 的落库终态） */
    protected function deleteUserRow(string $userId): void
    {
        DB::table('users')->where('id', $userId)->delete();
    }

    /** @var array<int, true> 本用例已建海样本（Chat 局部处理重复建海） */
    private array $sampleSeaIds = [];

    /**
     * Chat 样本局部处理重复建海：同一用例内 makeConversation / makePersonaConversation /
     * 直接样板会重复建同 ID 海，幂等跳过保持 CanTestCase::makeSea 的严格 insert 契约
     * （schema 每用例重建，本标记随用例实例一起失效，无跨用例串扰）。
     */
    protected function makeSea(int $id, array $overrides = []): void
    {
        if (isset($this->sampleSeaIds[$id])) {
            return;
        }
        parent::makeSea($id, $overrides);
        $this->sampleSeaIds[$id] = true;
    }

    /** @var list<string> 跨进程屏障标记文件（tearDown 清理） */
    protected array $markerFiles = [];

    protected function markerFile(): string
    {
        // 屏障路径必须「尚不存在」：出现即代表对端事务已提交（tempnam 会立即建空文件，不可用）
        return $this->markerFiles[] = sys_get_temp_dir() . '/fogport-chat-barrier-' . bin2hex(random_bytes(8));
    }

    /**
     * 并行拉起 chat 工作进程（独立连接 PostgreSQL / Redis，同一时刻动手）。
     *
     * @param list<array> $jobs
     * @return list<array>
     * @throws JsonException
     */
    protected function runWorkers(array $jobs): array
    {
        $worker = __DIR__ . '/fixtures/chat-worker.php';
        $environment = getenv();
        $environment['CHAT_WORKER_START_AT'] = sprintf('%.6F', microtime(true) + 1.5);

        $processes = [];
        foreach ($jobs as $index => $job) {
            $environment['CHAT_WORKER_INPUT'] = json_encode($job, JSON_THROW_ON_ERROR);
            $environment['CHAT_WORKER_INDEX'] = (string) $index;
            $processes[] = [proc_open(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($worker), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3), $environment), $pipes];
        }

        $results = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "工作进程异常退出：$stderr");
            try {
                $results[] = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $decodeFailure) {
                self::fail("工作进程输出不是合法 JSON：{$decodeFailure->getMessage()}\nSTDOUT:\n$stdout\nSTDERR:\n$stderr");
            }
        }

        return $results;
    }
}
