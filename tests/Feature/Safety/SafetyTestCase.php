<?php

declare(strict_types=1);

namespace tests\Feature\Safety;

use app\Modules\Safety\Model\Report;
use app\Modules\Safety\Service\BlockCache;
use app\Modules\Safety\Service\BlockService;
use app\Modules\Safety\Service\DeviceFingerprintService;
use app\Modules\Safety\Service\ReportService;
use app\Modules\Safety\Service\TargetRegistry;
use Illuminate\Support\Facades\DB;
use tests\Support\HttpKernel;
use tests\Support\IdentityTestApp;
use tests\Support\StubModerationHandler;
use tests\Support\StubTargetResolver;
use Webman\Event\Event;
use tests\Feature\Identity\IdentityTestCase;

/**
 * Safety 集成测试基类：真实 PostgreSQL + Redis（遵循 IdentityTestCase 的环境变量门控，
 * 未配置 IDENTITY_TEST_* 时整类跳过，绝不连接默认开发 / 生产库）。
 *
 * 载体解析与自动处置用进程内桩；事件监听经 Webman\Event\Event::on 捕获并在 tearDown 注销。
 */
abstract class SafetyTestCase extends IdentityTestCase
{
    protected TargetRegistry $registry;
    protected BlockService $blocks;
    protected ReportService $reports;
    protected BlockCache $cache;
    protected DeviceFingerprintService $fingerprints;

    protected StubTargetResolver $canResolver;
    protected StubTargetResolver $commentResolver;
    protected StubTargetResolver $conversationResolver;
    protected StubModerationHandler $canHandler;
    protected StubModerationHandler $commentHandler;
    protected StubModerationHandler $conversationHandler;

    /** @var array<string, list<array>> 捕获到的事件载荷 */
    protected array $events = [];

    /** @var array<string, list<int>> */
    private array $listenerIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        // 加载真实 config（含 safety）并注册生产事件监听（如 identity.user_deleted 的清理监听器）
        HttpKernel::boot();

        $this->cache = new BlockCache(IdentityTestApp::redis(), (int) config('safety.block_cache_ttl'));
        $this->registry = new TargetRegistry();
        $this->blocks = new BlockService($this->registry, $this->cache);
        $this->reports = new ReportService($this->registry, $this->facade, (int) config('safety.auto_moderation_threshold'));
        $this->fingerprints = new DeviceFingerprintService(HttpKernel::FINGERPRINT_SECRET);

        $this->canResolver = new StubTargetResolver(Report::TARGET_CAN);
        $this->commentResolver = new StubTargetResolver(Report::TARGET_COMMENT);
        $this->conversationResolver = new StubTargetResolver(Report::TARGET_CONVERSATION);
        $this->canHandler = new StubModerationHandler(Report::TARGET_CAN);
        $this->commentHandler = new StubModerationHandler(Report::TARGET_COMMENT);
        $this->conversationHandler = new StubModerationHandler(Report::TARGET_CONVERSATION);
        $this->conversationHandler->auto = false;
        $this->registerStubTargets();

        $this->events = [];
        $this->listenerIds = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->listenerIds as $event => $ids) {
            foreach ($ids as $id) {
                Event::off($event, $id);
            }
        }
        $this->listenerIds = [];
        parent::tearDown();
    }

    /** 把三个载体的解析器与处置器注册进桩注册表 */
    protected function registerStubTargets(): void
    {
        $this->registry->registerResolver(Report::TARGET_CAN, $this->canResolver);
        $this->registry->registerResolver(Report::TARGET_COMMENT, $this->commentResolver);
        $this->registry->registerResolver(Report::TARGET_CONVERSATION, $this->conversationResolver);
        $this->registry->registerHandler(Report::TARGET_CAN, $this->canHandler);
        $this->registry->registerHandler(Report::TARGET_COMMENT, $this->commentHandler);
        $this->registry->registerHandler(Report::TARGET_CONVERSATION, $this->conversationHandler);
    }

    /** 捕获指定事件（登记到进程事件表，tearDown 注销） */
    protected function listen(string $event): void
    {
        $this->listenerIds[$event][] = Event::on($event, function (array $payload) use ($event): void {
            $this->events[$event][] = $payload;
        });
    }

    /** 走完整注册流程创建用户（可指定信任分） */
    protected function makeUser(?string $credential = null, int $trustScore = 10): array
    {
        $session = $this->registerVia('wechat', $credential ?? ('u-' . bin2hex(random_bytes(8))));
        if ($trustScore !== 10) {
            DB::table('users')->where('id', $session['user']['id'])->update(['trust_score' => $trustScore]);
        }

        return $session;
    }

    /** 清空 Redis 中的限流桶与拉黑缓存键 */
    protected function flushRedisKeys(array $keys): void
    {
        if ($keys !== []) {
            IdentityTestApp::redis()->command('del', $keys);
        }
    }
}
