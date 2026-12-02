<?php

declare(strict_types=1);

namespace tests\Feature\Safety;

use app\exception\ErrorCode;
use app\Modules\Safety\Contract\ModerationProviderInterface;
use app\Modules\Safety\DTO\ModerationTask;
use app\Modules\Safety\Model\Report;
use app\Modules\Safety\Service\ModerationService;
use app\support\UuidV7;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * 举报与众包自动处置：权重累计达阈值时在同一事务内处置并结案；
 * CAN → SHADOW_HIDDEN、COMMENT → FOLDED、CONVERSATION 仅落库；
 * 重复举报 409、自举报 400；目标 UUID 大小写混用归一化为同一小写串贯穿解析 / 咨询锁 / 落库 / 事件；
 * 多进程并发下载体级 PG 事务咨询锁（DbLock::advisoryXactLock）保证精确触发一次。
 */
final class ReportTest extends SafetyTestCase
{
    public function testCanReportsReachThresholdTriggerShadowHideAndCloseReports(): void
    {
        $owner = $this->makeUser()['user']['id'];
        [$r1, $r2] = [$this->makeUser(trustScore: 50), $this->makeUser(trustScore: 50)];
        $canId = UuidV7::generate();
        $this->canResolver->add($canId, $owner);
        $this->listen('safety.content_auto_moderated');

        $first = $this->reports->submit($r1['user']['id'], 'CAN', $canId, 'YP');
        $this->assertSame(['id', 'target_type', 'target_id', 'status'], array_keys($first));
        $this->assertSame(Report::STATUS_PENDING, $first['status'], '未达阈值只落库');
        $this->assertSame([], $this->canHandler->applied, '未达阈值不触发处置');
        $this->assertArrayNotHasKey('safety.content_auto_moderated', $this->events);

        // 阈值取自真实 config（默认 100）：50 + 50 达标，同一事务内处置并结案
        $threshold = (int) config('safety.auto_moderation_threshold');
        $this->assertSame(100, $threshold);
        $second = $this->reports->submit($r2['user']['id'], 'CAN', $canId, 'HARASSMENT');
        $this->assertSame(Report::STATUS_CLOSED, $second['status']);

        $this->assertSame([$canId], $this->canHandler->applied, '处置器恰好被调用一次');
        $this->assertSame(2, self::rowCount('reports'), '两条举报都结案');
        $this->assertSame(0, (int) DB::table('reports')->where('status', Report::STATUS_PENDING)->count());
        $this->assertCount(1, $this->events['safety.content_auto_moderated'] ?? []);
        $this->assertSame(
            ['target_type' => 'CAN', 'target_id' => $canId, 'action' => 'SHADOW_HIDDEN'],
            $this->events['safety.content_auto_moderated'][0],
        );
        // 响应不含权重，防探测阈值进度
        $this->assertArrayNotHasKey('weight', $second);
    }

    public function testCommentReportsTriggerFold(): void
    {
        $owner = $this->makeUser()['user']['id'];
        $reporter = $this->makeUser(trustScore: 100);
        $commentId = UuidV7::generate();
        $this->commentResolver->add($commentId, $owner);
        $this->commentHandler->actions[$commentId] = 'FOLDED';
        $this->listen('safety.content_auto_moderated');

        $result = $this->reports->submit($reporter['user']['id'], 'COMMENT', $commentId, 'AD');

        $this->assertSame(Report::STATUS_CLOSED, $result['status']);
        $this->assertSame([$commentId], $this->commentHandler->applied);
        $this->assertSame(
            ['target_type' => 'COMMENT', 'target_id' => $commentId, 'action' => 'FOLDED'],
            $this->events['safety.content_auto_moderated'][0],
        );
    }

    public function testConversationReportsNeverAutoModerate(): void
    {
        $owner = $this->makeUser()['user']['id'];
        $reporter = $this->makeUser(trustScore: 100);
        $conversationId = UuidV7::generate();
        $this->conversationResolver->add($conversationId, $owner);
        $this->listen('safety.content_auto_moderated');

        $result = $this->reports->submit($reporter['user']['id'], 'CONVERSATION', $conversationId, 'PORN');

        $this->assertSame(Report::STATUS_PENDING, $result['status'], 'CONVERSATION 权重再高也不自动处置');
        $this->assertSame([], $this->conversationHandler->applied);
        $this->assertSame(1, (int) DB::table('reports')->where('status', Report::STATUS_PENDING)->count());
        $this->assertArrayNotHasKey('safety.content_auto_moderated', $this->events);
    }

    public function testHandlerDecliningLeavesReportsPendingForManualReview(): void
    {
        $owner = $this->makeUser()['user']['id'];
        $reporter = $this->makeUser(trustScore: 100);
        $canId = UuidV7::generate();
        $this->canResolver->add($canId, $owner);
        $this->canHandler->actions[$canId] = null;
        $this->listen('safety.content_auto_moderated');

        $result = $this->reports->submit($reporter['user']['id'], 'CAN', $canId, 'YP');

        $this->assertSame(Report::STATUS_PENDING, $result['status'], '处置器放弃时举报保持有效等待人工复核');
        $this->assertArrayNotHasKey('safety.content_auto_moderated', $this->events);
        $this->assertSame(1, (int) DB::table('reports')->where('status', Report::STATUS_PENDING)->count());
    }

    public function testDuplicateReportFromSameReporterIsRejected(): void
    {
        $owner = $this->makeUser()['user']['id'];
        $reporter = $this->makeUser();
        $canId = UuidV7::generate();
        $this->canResolver->add($canId, $owner);

        $this->reports->submit($reporter['user']['id'], 'CAN', $canId, 'YP');
        $this->assertBusinessError(
            fn () => $this->reports->submit($reporter['user']['id'], 'CAN', $canId, 'AD'),
            ErrorCode::REPORT_DUPLICATED, 409,
        );
        $this->assertSame(1, self::rowCount('reports'));
    }

    /** 目标 UUID 大小写混用：归一化为同一小写串，解析、落库、事件、重复判定都一致 */
    public function testMixedCaseTargetIdNormalizesAcrossResolveWriteAndEvent(): void
    {
        $owner = $this->makeUser()['user']['id'];
        [$r1, $r2] = [$this->makeUser(trustScore: 50), $this->makeUser(trustScore: 50)];
        $canId = UuidV7::generate();
        $this->canResolver->add($canId, $owner);
        $this->listen('safety.content_auto_moderated');

        // 大写目标可被解析（小写串贯穿解析）：响应与事件 payload 都是归一化后的小写
        $first = $this->reports->submit($r1['user']['id'], 'CAN', strtoupper($canId), 'YP');
        $this->assertSame(Report::STATUS_PENDING, $first['status'], '未达阈值只落库');
        $this->assertSame($canId, $first['target_id'], 'target_id 必须归一化为小写');

        // 同一举报者换大小写重复举报：与全小写等价命中唯一约束 409
        $this->assertBusinessError(
            fn () => $this->reports->submit($r1['user']['id'], 'CAN', strtoupper($canId), 'AD'),
            ErrorCode::REPORT_DUPLICATED, 409,
        );

        // 第二位举报者用小写提交：与前面的「大写提交」累计同一目标的权重并触发
        $second = $this->reports->submit($r2['user']['id'], 'CAN', $canId, 'HARASSMENT');
        $this->assertSame(Report::STATUS_CLOSED, $second['status']);
        $this->assertSame([$canId], $this->canHandler->applied, '处置器恰好被调用一次（归一化后的小写 id）');
        $this->assertSame(2, self::rowCount('reports'));
        $this->assertSame(
            ['target_type' => 'CAN', 'target_id' => $canId, 'action' => 'SHADOW_HIDDEN'],
            $this->events['safety.content_auto_moderated'][0] ?? null,
            '事件 payload 的 target_id 必须是小写',
        );
    }

    /**
     * 多进程并发 + 大小写混用：两个权重 50 的举报者对同一 CAN 分别用大写 / 小写目标提交，
     * 归一化后共用同一把载体级 PG 事务咨询锁串行写入与阈值判定，恰好触发一次自动处置。
     *
     * @throws JsonException
     */
    public function testConcurrentMixedCaseReportsTriggerModerationExactlyOnce(): void
    {
        $owner = $this->makeUser()['user']['id'];
        [$r1, $r2] = [$this->makeUser(trustScore: 50), $this->makeUser(trustScore: 50)];
        $canId = UuidV7::generate();

        // 工作进程内注册同样的 CAN 桩（桩按小写键登记，模拟 PG 对 UUID 的不区分大小写匹配）
        $results = $this->runReportWorkers([
            ['reporter_id' => $r1['user']['id'], 'target_id' => strtoupper($canId), 'target_user_id' => $owner],
            ['reporter_id' => $r2['user']['id'], 'target_id' => $canId, 'target_user_id' => $owner],
        ]);

        foreach ($results as $result) {
            $this->assertArrayNotHasKey('error', $result, '并发举报必须是业务成功，不能是未预期异常：' . json_encode($result));
            $this->assertTrue($result['ok']);
        }
        // 先提交者返回 1（未达阈值），后提交者串行后读到 100 并触发，返回 2——恰好一次；
        // 若大小写分裂锁键，两个进程会并发各自读到 50 < 100，一次都不触发
        $statuses = array_map(static fn (array $result): int => $result['result']['status'], $results);
        sort($statuses);
        $this->assertSame([Report::STATUS_PENDING, Report::STATUS_CLOSED], $statuses, '大小写混用必须共用同一把载体级咨询锁');
        $this->assertSame($canId, $results[0]['result']['target_id'], '大写入参的响应 target_id 归一化为小写');

        $rows = DB::table('reports')->where('target_id', $canId)->orderBy('reporter_id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(0, $rows->where('status', Report::STATUS_PENDING)->count(), '触发后全部结案');

        $marks = file($this->markFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertIsArray($marks);
        $this->assertCount(1, $marks, '多进程并发下处置器合计只触发一次：' . json_encode($marks));
    }

    /** 队列入参归一化与非法消息边界：大写 UUID 与 HTTP 提交共用同一锁键；非法 UUID 静默丢弃 */
    public function testConsumeNormalizesUuidAndSilentlyDropsInvalidMessages(): void
    {
        $owner = $this->makeUser()['user']['id'];
        [$r1, $r2] = [$this->makeUser(), $this->makeUser()];
        $canId = UuidV7::generate();
        $this->canResolver->add($canId, $owner);
        $this->listen('safety.content_auto_moderated');

        // 两条权重很小的有效举报（未达阈值，保持待处置）
        $this->reports->submit($r1['user']['id'], 'CAN', $canId, 'YP');
        $this->reports->submit($r2['user']['id'], 'CAN', $canId, 'AD');

        $provider = new class implements ModerationProviderInterface {
            public function inspect(ModerationTask $task): bool
            {
                return true;
            }
        };
        $service = new ModerationService($this->registry, $provider);

        // 大写 UUID 的队列消息：归一化为小写后处置同一目标，结案既有小写举报
        $service->consume(['target_type' => 'CAN', 'target_id' => strtoupper($canId)]);
        $this->assertSame([$canId], $this->canHandler->applied, '队列大写入参必须归一化为小写后命中同一目标');
        $this->assertSame(0, (int) DB::table('reports')->where('status', Report::STATUS_PENDING)->count());
        $this->assertSame(
            ['target_type' => 'CAN', 'target_id' => $canId, 'action' => 'SHADOW_HIDDEN'],
            $this->events['safety.content_auto_moderated'][0] ?? null,
        );

        // 非法 UUID（非法形状 / 长度不足 / 非字符串）与缺字段：静默丢弃，不再触发处置
        $service->consume(['target_type' => 'CAN', 'target_id' => 'not-a-uuid']);
        $service->consume(['target_type' => 'CAN', 'target_id' => strtoupper(substr($canId, 0, 35))]);
        $service->consume(['target_type' => 'CAN', 'target_id' => ['array']]);
        $service->consume(['target_type' => 'CAN']);
        $service->consume([]);
        $this->assertCount(1, $this->canHandler->applied);
        $this->assertCount(1, $this->events['safety.content_auto_moderated'] ?? []);
    }

    public function testSelfReportAndMissingTargetAndUnknownReasonAreRejected(): void
    {
        $owner = $this->makeUser()['user']['id'];
        $canId = UuidV7::generate();
        $this->canResolver->add($canId, $owner);

        $this->assertBusinessError(
            fn () => $this->reports->submit($owner, 'CAN', $canId, 'YP'),
            ErrorCode::INVALID_PARAM, 400, '不能举报自己的内容',
        );
        $this->assertBusinessError(
            fn () => $this->reports->submit($owner, 'CAN', UuidV7::generate(), 'YP'),
            ErrorCode::NOT_FOUND, 404,
        );
        $this->assertBusinessError(
            fn () => $this->reports->submit($owner, 'CAN', $canId, 'SPAM'),
            ErrorCode::INVALID_PARAM, 400,
        );
        $this->assertSame(0, self::rowCount('reports'));
    }

    public function testWeightFloorIsOneWhenTrustScoreIsLow(): void
    {
        $owner = $this->makeUser()['user']['id'];
        $reporter = $this->makeUser();
        DB::table('users')->where('id', $reporter['user']['id'])->update(['trust_score' => 0]);
        $canId = UuidV7::generate();
        $this->canResolver->add($canId, $owner);

        $this->reports->submit($reporter['user']['id'], 'CAN', $canId, 'YP');

        $this->assertSame(1, (int) DB::table('reports')->where('target_id', $canId)->value('weight'), '保底权重 1');
    }

    /**
     * 多进程并发举报同一 CAN：载体级 PG 事务咨询锁（DbLock::advisoryXactLock）串行写入与阈值判定，
     * 两个权重 50 的举报者并发提交，恰好触发一次自动处置。
     *
     * @throws JsonException
     */
    public function testConcurrentReportsTriggerModerationExactlyOnce(): void
    {
        $owner = $this->makeUser()['user']['id'];
        [$r1, $r2] = [$this->makeUser(trustScore: 50), $this->makeUser(trustScore: 50)];
        $canId = UuidV7::generate();

        // 工作进程内注册同样的 CAN 桩：targetId → owner
        $results = $this->runReportWorkers([
            ['reporter_id' => $r1['user']['id'], 'target_id' => $canId, 'target_user_id' => $owner],
            ['reporter_id' => $r2['user']['id'], 'target_id' => $canId, 'target_user_id' => $owner],
        ]);

        foreach ($results as $result) {
            $this->assertArrayNotHasKey('error', $result, '并发举报必须是业务成功，不能是未预期异常：' . json_encode($result));
            $this->assertTrue($result['ok']);
        }
        // 先提交者返回 1（未达阈值），后提交者串行后读到 100 并触发，返回 2——恰好一次
        $statuses = array_map(static fn (array $result): int => $result['result']['status'], $results);
        sort($statuses);
        $this->assertSame([Report::STATUS_PENDING, Report::STATUS_CLOSED], $statuses);

        $rows = DB::table('reports')->where('target_id', $canId)->orderBy('reporter_id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(0, $rows->where('status', Report::STATUS_PENDING)->count(), '触发后全部结案');

        $marks = file($this->markFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertIsArray($marks);
        $this->assertCount(1, $marks, '多进程并发下处置器合计只触发一次：' . json_encode($marks));
    }

    /**
     * 异步机审消费流（moderation-normal 委托 ModerationService）：Provider 判定违规后，
     * 与众包举报共用载体级 PG 事务咨询锁，在同一事务内处置并结案既有有效举报。
     */
    public function testAsyncModerationConsumeAppliesHandlerAndClosesPendingReports(): void
    {
        $owner = $this->makeUser()['user']['id'];
        [$r1, $r2] = [$this->makeUser(), $this->makeUser()];
        $canId = UuidV7::generate();
        $this->canResolver->add($canId, $owner);
        $this->listen('safety.content_auto_moderated');

        // 两条权重很小的有效举报（未达阈值，保持待处置）
        $this->reports->submit($r1['user']['id'], 'CAN', $canId, 'YP');
        $this->reports->submit($r2['user']['id'], 'CAN', $canId, 'AD');
        $this->assertSame([], $this->canHandler->applied);
        $this->assertSame(2, (int) DB::table('reports')->where('status', Report::STATUS_PENDING)->count());

        $provider = new class implements ModerationProviderInterface {
            public function inspect(ModerationTask $task): bool
            {
                return true;
            }
        };
        (new ModerationService($this->registry, $provider))->consume(['target_type' => 'CAN', 'target_id' => $canId]);

        $this->assertSame([$canId], $this->canHandler->applied, '机审判定违规后处置器恰好被调用一次');
        $this->assertSame(0, (int) DB::table('reports')->where('status', Report::STATUS_PENDING)->count(), '既有有效举报全部结案');
        $this->assertSame(
            ['target_type' => 'CAN', 'target_id' => $canId, 'action' => 'SHADOW_HIDDEN'],
            $this->events['safety.content_auto_moderated'][0] ?? null,
        );

        // 不支持自动处置的载体、消息形状非法：静默丢弃，不得再触发处置
        (new ModerationService($this->registry, $provider))->consume(['target_type' => 'CONVERSATION', 'target_id' => UuidV7::generate()]);
        (new ModerationService($this->registry, $provider))->consume(['target_type' => 'CAN']);
        (new ModerationService($this->registry, $provider))->consume([]);
        $this->assertCount(1, $this->canHandler->applied);
    }

    /** @var string|null 跨进程的处置器触发标记文件 */
    private ?string $markFile = null;

    /**
     * 并行拉起举报工作进程（独立连接 PostgreSQL / Redis，同一时刻动手）。
     *
     * @return list<array>
     * @throws JsonException
     */
    private function runReportWorkers(array $jobs): array
    {
        $worker = __DIR__ . '/fixtures/report-worker.php';
        $this->markFile ??= tempnam(sys_get_temp_dir(), 'fogport-moderation-');
        file_put_contents((string) $this->markFile, '');

        $environment = getenv();
        $environment['SAFETY_WORKER_START_AT'] = sprintf('%.6F', microtime(true) + 1.5);
        $environment['SAFETY_WORKER_MARK_FILE'] = (string) $this->markFile;

        $processes = [];
        foreach ($jobs as $index => $job) {
            $environment['SAFETY_WORKER_INPUT'] = json_encode($job, JSON_THROW_ON_ERROR);
            $environment['SAFETY_WORKER_INDEX'] = (string) $index;
            $processes[] = [proc_open(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($worker), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 4), $environment), $pipes];
        }

        $results = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "工作进程异常退出：$stderr");
            $results[] = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        }

        return $results;
    }
}
