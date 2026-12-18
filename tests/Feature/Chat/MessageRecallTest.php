<?php

declare(strict_types=1);

namespace tests\Feature\Chat;

use app\exception\ErrorCode;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use ReflectionProperty;
use RuntimeException;
use Webman\Config;

/**
 * M10 消息撤回与跨端离线同步（真实 PG + Redis + HTTP 边界）：
 * - 可控时钟（Carbon test API，零 sleep）覆盖窗口内 / 恰好 120 秒边界 / 超时；
 * - 已读不影响撤回；他人消息与 SYSTEM_REVEAL / SYSTEM_RECALL 一律 409 不可撤回；
 * - 重复撤回幂等返回同一 {target_seq, recall_seq}，不推进 seq、不重复推送；
 * - 已撤回消息的旧 client_msg_id 重发统一 409 且不泄露原文；
 * - 撤回更新 last_msg_preview 且不清空归档；after_seq / before_seq（含空白控制页）正确返回
 *   占位与 SYSTEM_RECALL；拉黑期间 404、解除后仍显示撤回占位；禁言用户可撤回本人消息；
 * - 撤回写开关两态（生产默认关闭）：关闭时新撤回 409 MESSAGE_RECALL_DISABLED、已撤回重试幂等
 *   与读端契约保持、事务任一步注入失败整体回滚（控制行 / seq / 预览 / 正文 / 撤回字段 / 队列）；
 * - IMAGE 前向兼容白名单（写入端待 M9）；多进程并发（双请求撤同一条、撤回与发送 / 亮相 / 拉黑竞争）。
 */
final class MessageRecallTest extends ChatTestCase
{
    protected function tearDown(): void
    {
        // 可控时钟必须恢复真实时钟，避免串扰同进程后续用例
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function testRecallWindowBoundariesWithControlledClock(): void
    {
        $t0 = CarbonImmutable::now();
        CarbonImmutable::setTestNow($t0);
        $fixture = $this->makeConversation();
        $author = $fixture['author'];
        $conversationId = $fixture['conversation']['id'];

        // 窗口内（119 秒）：撤回成功
        $this->sendViaHttp($author, $conversationId, ['client_msg_id' => 'window-1', 'body' => ['text' => '窗口内撤回']]);
        CarbonImmutable::setTestNow($t0->addSeconds(119));
        $first = $this->recallViaHttp($author, $conversationId, 1, 200, ErrorCode::SUCCESS);
        $this->assertSame(['target_seq' => '1', 'recall_seq' => '2'], $first);

        // 恰好 120 秒边界：允许撤回
        CarbonImmutable::setTestNow($t0->addSeconds(240));
        $this->sendViaHttp($author, $conversationId, ['client_msg_id' => 'window-2', 'body' => ['text' => '边界撤回']]);
        CarbonImmutable::setTestNow($t0->addSeconds(360));
        $second = $this->recallViaHttp($author, $conversationId, 3, 200, ErrorCode::SUCCESS);
        $this->assertSame(['target_seq' => '3', 'recall_seq' => '4'], $second);

        // 超过 120 秒（121 秒）：409 已过期，零写入
        CarbonImmutable::setTestNow($t0->addSeconds(500));
        $this->sendViaHttp($author, $conversationId, ['client_msg_id' => 'window-3', 'body' => ['text' => '超时未撤回']]);
        CarbonImmutable::setTestNow($t0->addSeconds(621));
        $this->recallViaHttp($author, $conversationId, 5, 409, ErrorCode::MESSAGE_RECALL_EXPIRED);
        $this->assertNull(DB::table('messages')->where('conversation_id', $conversationId)->where('seq', 5)->value('recalled_at'));
        $this->assertSame(5, (int) DB::table('conversations')->where('id', $conversationId)->value('last_seq'));

        // 微秒级精确边界：恰好 120 秒（含微秒一致）放行
        CarbonImmutable::setTestNow($t0->addSeconds(700));
        $this->sendViaHttp($author, $conversationId, ['client_msg_id' => 'window-4', 'body' => ['text' => '微秒边界放行']]);
        CarbonImmutable::setTestNow($t0->addSeconds(700)->addSeconds(120));
        $this->recallViaHttp($author, $conversationId, 6, 200, ErrorCode::SUCCESS);

        // 超窗任意微秒（120 秒 + 1 微秒）：409 已过期
        CarbonImmutable::setTestNow($t0->addSeconds(900));
        $this->sendViaHttp($author, $conversationId, ['client_msg_id' => 'window-5', 'body' => ['text' => '微秒超窗拒绝']]);
        CarbonImmutable::setTestNow($t0->addSeconds(900)->addSeconds(120)->addMicrosecond());
        $this->recallViaHttp($author, $conversationId, 8, 409, ErrorCode::MESSAGE_RECALL_EXPIRED);
        $this->assertSame(8, (int) DB::table('conversations')->where('id', $conversationId)->value('last_seq'));
    }

    public function testReadDoesNotBlockRecallWithinWindow(): void
    {
        $fixture = $this->makeConversation();
        $author = $fixture['author'];
        $conversationId = $fixture['conversation']['id'];

        $this->sendViaHttp($author, $conversationId, ['body' => ['text' => '对方已读仍可撤回']]);
        $this->postRaw($fixture['initiator'], "/v1/conversations/$conversationId/read", ['last_read_seq' => '1'], 200);

        $result = $this->recallViaHttp($author, $conversationId, 1, 200, ErrorCode::SUCCESS);
        $this->assertSame(['target_seq' => '1', 'recall_seq' => '2'], $result);
    }

    public function testRecallTargetValidationMatrix(): void
    {
        $fixture = $this->makeConversation();
        $author = $fixture['author'];
        $initiator = $fixture['initiator'];
        $conversationId = $fixture['conversation']['id'];

        $this->sendViaHttp($author, $conversationId, ['body' => ['text' => '作者的消息']]);

        // 他人消息：409 不可撤回
        $this->recallViaHttp($initiator, $conversationId, 1, 409, ErrorCode::MESSAGE_RECALL_NOT_ALLOWED);

        // SYSTEM_REVEAL 控制消息：409 不可撤回（亮相不可逆）
        $personaFixture = $this->makePersonaConversation();
        $this->postEmptyObject($personaFixture['author'], "/v1/conversations/{$personaFixture['conversation']['id']}/reveal");
        $this->recallViaHttp($personaFixture['author'], $personaFixture['conversation']['id'], 1, 409, ErrorCode::MESSAGE_RECALL_NOT_ALLOWED);

        // SYSTEM_RECALL 控制消息：409 不可撤回（撤回不可再撤回）
        $this->recallViaHttp($author, $conversationId, 1, 200, ErrorCode::SUCCESS);
        $this->recallViaHttp($author, $conversationId, 2, 409, ErrorCode::MESSAGE_RECALL_NOT_ALLOWED);

        // 同会话不存在的 seq：404 通用 NOT_FOUND
        $this->recallViaHttp($author, $conversationId, 999, 404, ErrorCode::NOT_FOUND);

        // 不存在 / 非成员会话：统一 404 CONVERSATION_NOT_FOUND
        $stranger = $this->makeCanUser();
        $this->recallViaHttp($stranger, $conversationId, 1, 404, ErrorCode::CONVERSATION_NOT_FOUND);
        $this->recallViaHttp($author, '019b0000-0000-7000-8000-00000000miss', 1, 404, ErrorCode::CONVERSATION_NOT_FOUND);

        // 非法 seq 形状：路由参数 400（'0' 恒不存在（seq >= 1）按形状拒绝、非法十进制 / 超出 BIGINT / 负数）
        foreach (['0', 'abc', '1.5', '0x10', '9223372036854775808', '-1'] as $badSeq) {
            $response = $this->kernel()->request('POST', "/v1/conversations/$conversationId/messages/$badSeq/recall", [
                'token' => $author['token'],
                'remoteIp' => '198.18.99.7',
                'rawBody' => '{}',
                'contentType' => 'application/json',
            ]);
            $this->assertSame(400, $response->status(), "非法 seq「{$badSeq}」必须 400：{$response->rawBody()}");
        }

        // 请求体白名单：仅接受空 JSON 对象
        foreach (['{"reason":"误发"}', '[]', 'null'] as $badBody) {
            $response = $this->kernel()->request('POST', "/v1/conversations/$conversationId/messages/999/recall", [
                'token' => $author['token'],
                'remoteIp' => '198.18.99.7',
                'rawBody' => $badBody,
                'contentType' => 'application/json',
            ]);
            $this->assertSame(400, $response->status(), "非法请求体「{$badBody}」必须 400：{$response->rawBody()}");
        }
    }

    public function testRepeatRecallIsIdempotentWithoutExtraWritesOrPushes(): void
    {
        $fixture = $this->makeConversation();
        $author = $fixture['author'];
        $conversationId = $fixture['conversation']['id'];

        $this->sendViaHttp($author, $conversationId, ['body' => ['text' => '幂等撤回']]);
        // 只观察撤回投递：先清掉发送阶段的 CHAT_SYNC 任务
        $this->flushRealtimeQueue();
        $first = $this->recallViaHttp($author, $conversationId, 1, 200, ErrorCode::SUCCESS);
        $this->assertCount(1, $this->queuedRealtimeJobs(), '首次撤回投递一次 CHAT_SYNC');
        $this->flushRealtimeQueue();

        // 重复撤回：同一结果、零写入、零提醒
        $repeat = $this->recallViaHttp($author, $conversationId, 1, 200, ErrorCode::SUCCESS);
        $this->assertSame($first, $repeat);
        $this->assertSame([], $this->queuedRealtimeJobs());
        $messages = DB::table('messages')->where('conversation_id', $conversationId)->orderBy('seq')->get();
        $this->assertCount(2, $messages, '不得产生第二条控制消息');
        $this->assertSame('2', (string) DB::table('conversations')->where('id', $conversationId)->value('last_seq'));
        $this->assertSame('2', (string) $messages[1]->seq);
        $this->assertSame('2', (string) $messages[0]->recall_seq);
    }

    public function testRecallWriteSwitchGatesNewRecallsWhileIdempotentReplaySurvives(): void
    {
        $fixture = $this->makeConversation();
        $author = $fixture['author'];
        $initiator = $fixture['initiator'];
        $conversationId = $fixture['conversation']['id'];

        // 开启态（套件显式开启）：正常撤回成功
        $this->sendViaHttp($author, $conversationId, ['client_msg_id' => 'switch-1', 'body' => ['text' => '开关开启时撤回']]);
        $this->assertSame(['target_seq' => '1', 'recall_seq' => '2'], $this->recallViaHttp($author, $conversationId, 1, 200, ErrorCode::SUCCESS));
        $this->sendViaHttp($author, $conversationId, ['client_msg_id' => 'switch-2', 'body' => ['text' => '关闭后尝试撤回']]);
        $this->flushRealtimeQueue();

        // 关闭态（生产默认）：成员与拉黑复核照常，新撤回一律 409 MESSAGE_RECALL_DISABLED
        // （用例内不再手工恢复开关：ChatTestCase::tearDown 无论成败按原始值恢复并重建容器单例）
        $this->setHttpRecallEnabled(false);
        $this->recallViaHttp($author, $conversationId, 3, 409, ErrorCode::MESSAGE_RECALL_DISABLED);

        // 本人已成功撤回的重试幂等不受开关影响：同一结果、零写入零提醒
        $this->assertSame(['target_seq' => '1', 'recall_seq' => '2'], $this->recallViaHttp($author, $conversationId, 1, 200, ErrorCode::SUCCESS));

        // 身份 / 关系 / 目标错误契约不受开关影响（先复核成员与拉黑，再拦新撤回）
        $this->recallViaHttp($initiator, $conversationId, 1, 409, ErrorCode::MESSAGE_RECALL_NOT_ALLOWED);
        $this->recallViaHttp($author, $conversationId, 999, 404, ErrorCode::NOT_FOUND);
        $block = $this->blocks->blockUsersInternal($initiator['id'], $author['id'], 'CAN', '拉黑后撤回');
        $this->recallViaHttp($author, $conversationId, 3, 404, ErrorCode::CONVERSATION_NOT_FOUND);
        $this->blocks->unblock($initiator['id'], $block['id']);

        // 零写入零投递：开关拦截不得推进 seq、不得写撤回字段、不得清空原文
        $this->assertSame([], $this->queuedRealtimeJobs());
        $this->assertSame(3, (int) DB::table('conversations')->where('id', $conversationId)->value('last_seq'));
        $target = DB::table('messages')->where('conversation_id', $conversationId)->where('seq', 3)->first();
        $this->assertNull($target->recalled_at);
        $this->assertNull($target->recall_seq);
        $this->assertStringContainsString('关闭后尝试撤回', (string) $target->body, '开关拦截不得清空原文');

        // 历史占位与控制消息读端不受开关影响
        $messages = $this->getJson($initiator, "/v1/conversations/$conversationId/messages");
        $this->assertTrue($messages['items'][0]['recalled']);
        $this->assertSame([], $messages['items'][0]['body']);
        $this->assertSame('SYSTEM_RECALL', $messages['items'][1]['msg_type']);
    }

    public function testRecallSwitchHelperSavesLegalOriginalsAndRefusesInvalidConfig(): void
    {
        $configProp = new ReflectionProperty(Config::class, 'config');
        $flatCacheProp = new ReflectionProperty(Config::class, 'flatCache');
        $stateProp = new ReflectionProperty(ChatTestCase::class, 'originalRecallEnabled');
        $configValue = static fn (): mixed => $configProp->getValue()['chat']['recall_enabled'] ?? null;
        $resetState = static fn (): mixed => $stateProp->setValue(null, null);
        $forceConfigValue = static function (mixed $value) use ($configProp, $flatCacheProp): void {
            /** @var array<string, mixed> $config */
            $config = $configProp->getValue();
            $config['chat']['recall_enabled'] = $value;
            $configProp->setValue(null, $config);
            $flatCacheProp->setValue(null, []);
        };

        // 进入测试方法时的实际状态（setUp 已保存 original 并把 config 切为 true）：
        // finally 原样恢复这两项与 flatCache——不硬写任何假定值，避免把进入前可能非默认的
        // 真实配置丢成 false；「进入 setUp 前的真实值」与单例释放交给标准 tearDown 按保存态恢复
        $configOnEntry = $configValue();
        $stateOnEntry = $stateProp->getValue();

        try {
            // 合法初值 true：切换前原样保存，恢复调用按原值写回（两个合法初值之一）
            $forceConfigValue(true);
            $resetState();
            self::setHttpRecallEnabled(false);
            $this->assertFalse($configValue(), '切换必须生效为 false');
            $this->assertTrue($stateProp->getValue(), '原始 true 必须被原样保存');
            self::setHttpRecallEnabled(true);
            $this->assertTrue($configValue(), '按原值恢复为 true');

            // 合法初值 false（生产默认路径）：同样原样保存与恢复
            $forceConfigValue(false);
            $resetState();
            self::setHttpRecallEnabled(true);
            $this->assertTrue($configValue(), '切换必须生效为 true');
            $this->assertFalse($stateProp->getValue(), '原始 false 必须被原样保存');
            self::setHttpRecallEnabled(false);
            $this->assertFalse($configValue(), '按原值恢复为 false');

            // 非法初值（数字字符串）：明确失败且零改动——禁止静默改 false 掩盖配置错误
            $forceConfigValue('true');
            $resetState();
            try {
                self::setHttpRecallEnabled(true);
                self::fail('非法 chat.recall_enabled 必须明确失败');
            } catch (RuntimeException) {
                $this->assertSame('true', $configValue(), '非法原值不得被改动或静默修正');
            }

            // 缺失初值（键不存在）：同样明确失败且零改动（不得补默认值）；
            // 用 assertArrayNotHasKey 断言，区分「键缺失」与「显式 null」两种形态
            /** @var array<string, mixed> $config */
            $config = $configProp->getValue();
            unset($config['chat']['recall_enabled']);
            $configProp->setValue(null, $config);
            $flatCacheProp->setValue(null, []);
            try {
                self::setHttpRecallEnabled(false);
                self::fail('缺失的 chat.recall_enabled 必须明确失败');
            } catch (RuntimeException) {
                $this->assertArrayNotHasKey('recall_enabled', $configProp->getValue()['chat'], '缺失键不得被补默认值改动');
            }
        } finally {
            // 异常路径同样收敛：原样恢复进入用例时的 config 值、originalRecallEnabled
            // 保存态与 flatCache；本用例结束后由标准 tearDown（original 非空即恢复 +
            // 释放 MessageService 容器单例）还原进入 setUp 前的真实值
            $forceConfigValue($configOnEntry);
            $stateProp->setValue(null, $stateOnEntry);
        }
    }

    public function testFailedOriginalRowUpdateRollsBackWholeRecallTransaction(): void
    {
        $fixture = $this->makeConversation();
        $author = $fixture['author'];
        $conversationId = $fixture['conversation']['id'];
        $this->sendViaHttp($author, $conversationId, ['client_msg_id' => 'rollback-1', 'body' => ['text' => '撤回回滚基准']]);
        $before = DB::table('conversations')->where('id', $conversationId)->first();
        $this->flushRealtimeQueue();

        // 在原消息 UPDATE（事务最后一步写撤回字段）前注入失败：整个撤回事务必须回滚。
        // 预先构造注入异常并在捕获时断言同一实例，确保异常确实命中原消息 UPDATE、
        // 而非流程中其他 RuntimeException 被误捕
        $injected = new RuntimeException('注入撤回原消息更新失败');
        $this->onQueryContaining('recalled_at', static function () use ($injected): void {
            throw $injected;
        });
        try {
            $this->messages->recall($author['id'], $conversationId, 1);
            self::fail('注入失败必须使撤回事务失败');
        } catch (RuntimeException $e) {
            $this->assertSame($injected, $e, '必须是注入异常实例本身（注入命中目标 UPDATE）');
            $this->assertSame('注入撤回原消息更新失败', $e->getMessage());
        }

        // 控制消息行不残留、seq 不推进
        $this->assertSame(1, DB::table('messages')->where('conversation_id', $conversationId)->count());
        $this->assertSame(1, (int) DB::table('conversations')->where('id', $conversationId)->value('last_seq'));
        // 会话预览与活动时间保持原值
        $after = DB::table('conversations')->where('id', $conversationId)->first();
        $this->assertSame($before->last_msg_preview, $after->last_msg_preview);
        $this->assertSame($before->last_msg_at, $after->last_msg_at);
        // 原消息正文与撤回字段保持原值
        $message = DB::table('messages')->where('conversation_id', $conversationId)->where('seq', 1)->first();
        $this->assertStringContainsString('撤回回滚基准', (string) $message->body);
        $this->assertNull($message->recalled_at);
        $this->assertNull($message->recall_seq);
        // 队列零积压。边界说明：注入点位于原行 UPDATE，早于其后的 CHAT_SYNC_REQUIRED
        // afterCommit 注册——本断言只证明「注入失败后无任务入队（未注册故未投递）」，
        // 不证明「已注册 afterCommit 回调在回滚事务上被抑制」（该抑制由 Illuminate
        // DatabaseTransactionsManager 保证，见 app/bootstrap/Database.php 的 db.transactions 装配）
        $this->assertSame([], $this->queuedRealtimeJobs());

        // 无半途残留：重试撤回照常成功
        $this->assertSame(['target_seq' => '1', 'recall_seq' => '2'], $this->messages->recall($author['id'], $conversationId, 1));
    }

    public function testReplayedClientMsgIdAfterRecallConflictsWithoutLeakingBody(): void
    {
        $fixture = $this->makeConversation();
        $author = $fixture['author'];
        $conversationId = $fixture['conversation']['id'];
        $secret = '机密原文绝不复活';

        $this->sendViaHttp($author, $conversationId, ['client_msg_id' => 'k1', 'body' => ['text' => $secret]]);
        $this->recallViaHttp($author, $conversationId, 1, 200, ErrorCode::SUCCESS);

        // 已撤回键重发（同正文 / 异正文）：统一 409，响应与信封绝不回传原文
        foreach ([$secret, '换个正文也不行'] as $text) {
            $response = $this->kernel()->request('POST', "/v1/conversations/$conversationId/messages", [
                'token' => $author['token'],
                'remoteIp' => '198.18.99.7',
                'json' => ['client_msg_id' => 'k1', 'msg_type' => 'TEXT', 'body' => ['text' => $text]],
            ]);
            $this->assertSame(409, $response->status(), $response->rawBody());
            $body = $response->json();
            $this->assertSame(ErrorCode::SEQ_CONFLICT, $body['code']);
            $this->assertStringNotContainsString($secret, $response->rawBody(), '已撤回原文不得在任何响应出现');
        }

        // 零写入：不得按新消息复活
        $this->assertSame(2, DB::table('messages')->where('conversation_id', $conversationId)->count());
    }

    public function testRecallUpdatesPreviewWithoutUnarchivingOrLeakingBody(): void
    {
        $fixture = $this->makeConversation();
        $author = $fixture['author'];
        $initiator = $fixture['initiator'];
        $conversationId = $fixture['conversation']['id'];

        $this->sendViaHttp($author, $conversationId, ['body' => ['text' => '撤回前先归档']]);
        // 接收方归档后，发送方撤回：归档保持，预览固定文案，会话按最新活动上浮
        $this->patchPreferences($initiator, $conversationId, ['archived' => true]);
        $this->recallViaHttp($author, $conversationId, 1, 200, ErrorCode::SUCCESS);

        $conversation = DB::table('conversations')->where('id', $conversationId)->first();
        $this->assertSame('撤回了一条消息', $conversation->last_msg_preview);
        $this->assertNotNull($conversation->last_msg_at);
        $this->assertNotNull(DB::table('conversation_members')
            ->where('conversation_id', $conversationId)->where('user_id', $initiator['id'])->value('archived_at'), '撤回不清空归档');

        $recalled = DB::table('messages')->where('conversation_id', $conversationId)->where('seq', 1)->first();
        $this->assertSame('{}', (string) $recalled->body, '撤回原行 body 落库清空为 {}');
        $this->assertSame('2', (string) $recalled->recall_seq);
    }

    public function testRecallVisibleAcrossIncrementAndHistoryPagesIncludingControlOnlyPage(): void
    {
        $fixture = $this->makeConversation();
        $author = $fixture['author'];
        $viewer = $fixture['initiator'];
        $conversationId = $fixture['conversation']['id'];

        $this->sendViaHttp($author, $conversationId, ['client_msg_id' => 'p1', 'body' => ['text' => '保留的一']]);
        $this->sendViaHttp($author, $conversationId, ['client_msg_id' => 'p2', 'body' => ['text' => '撤回的二']]);
        $this->sendViaHttp($author, $conversationId, ['client_msg_id' => 'p3', 'body' => ['text' => '保留的三']]);
        $this->recallViaHttp($author, $conversationId, 2, 200, ErrorCode::SUCCESS);

        // after_seq 增量：已撤回原行占位（body 空对象 + recalled 字段），控制消息只含 target_seq
        $increment = $this->getJson($viewer, "/v1/conversations/$conversationId/messages?after_seq=1");
        $this->assertSame(['2', '3', '4'], array_column($increment['items'], 'seq'), json_encode($increment['items']));
        [$placeholder, $intact, $firstControl] = $increment['items'];
        $this->assertSame('TEXT', $placeholder['msg_type']);
        $this->assertTrue($placeholder['recalled']);
        $this->assertSame([], $placeholder['body'], '撤回占位绝不泄露原文');
        $this->assertStringContainsString('"body":{}', $this->lastRawBody("/v1/conversations/$conversationId/messages?after_seq=1", $viewer['token']), 'body 出站为 JSON 空对象形态');
        $this->assertSame('4', $placeholder['recall_seq']);
        $this->assertNotNull($placeholder['recalled_at']);
        $this->assertSame('PEER', $placeholder['sender']);
        $this->assertFalse($intact['recalled']);
        $this->assertSame('保留的三', $intact['body']['text']);
        $this->assertSame('SYSTEM_RECALL', $firstControl['msg_type']);
        $this->assertSame(['target_seq' => '2'], $firstControl['body']);
        $this->assertSame('4', $increment['page']['last_seq']);

        // after_seq 只含控制消息的空白页：同样按 page.last_seq 推进
        $controlOnly = $this->getJson($viewer, "/v1/conversations/$conversationId/messages?after_seq=3");
        $this->assertSame(['4'], array_column($controlOnly['items'], 'seq'));
        $this->assertSame('SYSTEM_RECALL', $controlOnly['items'][0]['msg_type']);
        $this->assertSame('4', $controlOnly['page']['last_seq']);

        // before_seq 历史翻页：占位与完整消息一致呈现
        $history = $this->getJson($viewer, "/v1/conversations/$conversationId/messages?before_seq=3");
        $this->assertSame(['1', '2'], array_column($history['items'], 'seq'));
        $this->assertFalse($history['has_more']);
        $this->assertTrue($history['items'][1]['recalled']);

        // 默认最近一页升序：完整序列
        $latest = $this->getJson($viewer, "/v1/conversations/$conversationId/messages");
        $this->assertSame(['1', '2', '3', '4'], array_column($latest['items'], 'seq'));
    }

    public function testBlockedRecallRejectedAndPlaceholderSurvivesUnblock(): void
    {
        $fixture = $this->makeConversation();
        $author = $fixture['author'];
        $viewer = $fixture['initiator'];
        $conversationId = $fixture['conversation']['id'];

        $this->sendViaHttp($author, $conversationId, ['body' => ['text' => '拉黑前后撤回']]);
        $this->recallViaHttp($author, $conversationId, 1, 200, ErrorCode::SUCCESS);

        // 拉黑期间：成员端点统一 404（撤回 / 读取都不可达）
        $block = $this->blocks->blockUsersInternal($author['id'], $viewer['id'], 'CAN', '一条罐头');
        $this->recallViaHttp($author, $conversationId, 1, 404, ErrorCode::CONVERSATION_NOT_FOUND);
        $this->getJson($viewer, "/v1/conversations/$conversationId/messages", 404);

        // 解除拉黑：撤回占位仍在，重复撤回幂等返回同一结果
        $this->blocks->unblock($author['id'], $block['id']);
        $messages = $this->getJson($viewer, "/v1/conversations/$conversationId/messages");
        $this->assertTrue($messages['items'][0]['recalled']);
        $this->assertSame([], $messages['items'][0]['body']);
        $this->assertStringContainsString('"body":{}', $this->lastRawBody("/v1/conversations/$conversationId/messages", $viewer['token']), 'body 出站为 JSON 空对象形态');
        $repeat = $this->recallViaHttp($author, $conversationId, 1, 200, ErrorCode::SUCCESS);
        $this->assertSame(['target_seq' => '1', 'recall_seq' => '2'], $repeat);
    }

    public function testMutedUserCanRecallOwnVisibleMessage(): void
    {
        $fixture = $this->makeConversation();
        $author = $fixture['author'];
        $conversationId = $fixture['conversation']['id'];

        $this->sendViaHttp($author, $conversationId, ['body' => ['text' => '禁言前的合规消息']]);
        DB::table('users')->where('id', $author['id'])->update(['status' => 2]);

        // 禁言只拦新增发言资格：撤回本人既有合规消息不受影响
        $result = $this->recallViaHttp($author, $conversationId, 1, 200, ErrorCode::SUCCESS);
        $this->assertSame(['target_seq' => '1', 'recall_seq' => '2'], $result);
    }

    public function testImageRecallForwardCompatibilityWhitelist(): void
    {
        // IMAGE 属撤回白名单（写入端待 M9）：直接落库的 IMAGE 消息可按同一协议撤回
        $fixture = $this->makeConversation();
        $author = $fixture['author'];
        $conversationId = $fixture['conversation']['id'];
        $this->sendViaHttp($author, $conversationId, ['body' => ['text' => '常规文本']]);

        DB::table('messages')->insert([
            'id' => UuidV7::generate(),
            'conversation_id' => $conversationId,
            'seq' => 2,
            'sender_user_id' => $author['id'],
            'msg_type' => 'IMAGE',
            'body' => '{"media_id":"019b0000-0000-7000-8000-0000000000ab"}',
            'client_msg_id' => 'image-probe-recall',
            // 撤回窗口自服务端创建时间起算：落库时刻必须取当前时钟，避免硬编码日期过期成定时炸弹
            'created_at' => CarbonImmutable::now()->format('Y-m-d\TH:i:s.uP'),
        ]);
        DB::table('conversations')->where('id', $conversationId)->update(['last_seq' => 2]);

        $result = $this->messages->recall($author['id'], $conversationId, 2);
        $this->assertSame(['target_seq' => '2', 'recall_seq' => '3'], $result);
        $image = DB::table('messages')->where('conversation_id', $conversationId)->where('seq', 2)->first();
        $this->assertSame('{}', (string) $image->body, '撤回的 IMAGE 原行 body 同样清空');
        $this->assertSame('3', (string) $image->recall_seq);
    }

    public function testConcurrentDoubleRecallCommitsExactlyOneControlMessage(): void
    {
        $fixture = $this->makeConversation();
        $author = $fixture['author'];
        $conversationId = $fixture['conversation']['id'];
        $this->sendViaHttp($author, $conversationId, ['body' => ['text' => '并发撤回目标']]);

        $results = $this->runWorkers([
            ['action' => 'recall', 'user_id' => $author['id'], 'conversation_id' => $conversationId, 'seq' => 1],
            ['action' => 'recall', 'user_id' => $author['id'], 'conversation_id' => $conversationId, 'seq' => 1],
            ['action' => 'recall', 'user_id' => $author['id'], 'conversation_id' => $conversationId, 'seq' => 1],
        ]);

        // 全部幂等成功并收敛到同一 recall_seq；恰好一条 SYSTEM_RECALL
        $recallSeqs = [];
        foreach ($results as $result) {
            $this->assertArrayNotHasKey('error', $result, json_encode($result));
            $this->assertTrue($result['ok'], json_encode($result));
            $this->assertSame('1', $result['result']['target_seq']);
            $recallSeqs[] = $result['result']['recall_seq'];
        }
        $this->assertCount(1, array_unique($recallSeqs), json_encode($recallSeqs));
        $controls = DB::table('messages')->where('conversation_id', $conversationId)->where('msg_type', 'SYSTEM_RECALL')->get();
        $this->assertCount(1, $controls);
        $this->assertSame('2', (string) $controls[0]->seq);
        $this->assertSame('2', (string) DB::table('conversations')->where('id', $conversationId)->value('last_seq'));
        $this->assertSame(2, DB::table('messages')->count());
    }

    public function testRecallAndSendCommitOrdersBothConvergeWithSingleControl(): void
    {
        // 先发送后撤回（锁屏障钉住顺序）：消息 + 控制消息，seq 无缺口
        $fixture = $this->makeConversation();
        $author = $fixture['author'];
        $conversationId = $fixture['conversation']['id'];
        $this->sendViaHttp($author, $conversationId, ['client_msg_id' => 'base-1', 'body' => ['text' => '基准消息']]);
        $marker = $this->markerFile();
        $results = $this->runWorkers([
            ['action' => 'send', 'user_id' => $author['id'], 'conversation_id' => $conversationId, 'client_msg_id' => 'race-s1', 'text' => '先于撤回的消息', 'marker_file' => $marker],
            ['action' => 'recall', 'user_id' => $author['id'], 'conversation_id' => $conversationId, 'seq' => 1, 'wait_marker_file' => $marker],
        ]);
        foreach ($results as $result) {
            $this->assertTrue($result['ok'], json_encode($result));
        }
        $this->assertSame(3, DB::table('messages')->count());
        $this->assertSame('3', (string) DB::table('conversations')->where('id', $conversationId)->value('last_seq'));
        $this->assertSame(1, DB::table('messages')->where('conversation_id', $conversationId)->where('msg_type', 'SYSTEM_RECALL')->count());

        // 先撤回后发送（锁屏障钉住顺序）：控制消息占 seq 2，新消息顺延 seq 3
        $fixture2 = $this->makeConversation();
        $author2 = $fixture2['author'];
        $conversationId2 = $fixture2['conversation']['id'];
        $this->sendViaHttp($author2, $conversationId2, ['client_msg_id' => 'base-2', 'body' => ['text' => '基准消息二']]);
        $marker = $this->markerFile();
        $results = $this->runWorkers([
            ['action' => 'recall', 'user_id' => $author2['id'], 'conversation_id' => $conversationId2, 'seq' => 1, 'marker_file' => $marker],
            ['action' => 'send', 'user_id' => $author2['id'], 'conversation_id' => $conversationId2, 'client_msg_id' => 'race-s2', 'text' => '晚于撤回的消息', 'wait_marker_file' => $marker],
        ]);
        foreach ($results as $result) {
            $this->assertTrue($result['ok'], json_encode($result));
        }
        $seqs = DB::table('messages')->where('conversation_id', $conversationId2)->orderBy('seq')->pluck('msg_type', 'seq')->all();
        $this->assertSame(['1' => 'TEXT', '2' => 'SYSTEM_RECALL', '3' => 'TEXT'], $seqs, json_encode($seqs));
        $this->assertSame('3', (string) DB::table('conversations')->where('id', $conversationId2)->value('last_seq'));
    }

    public function testRecallAndBlockAndRevealCommitOrdersStayConsistent(): void
    {
        // 先拉黑后撤回（锁屏障钉住顺序）：撤回 404 零写入
        $fixture = $this->makeConversation();
        $author = $fixture['author'];
        $conversationId = $fixture['conversation']['id'];
        $this->sendViaHttp($author, $conversationId, ['client_msg_id' => 'block-base', 'body' => ['text' => '拉黑竞争基准']]);
        $marker = $this->markerFile();
        $results = $this->runWorkers([
            ['action' => 'block', 'user_id' => $author['id'], 'peer_id' => $fixture['initiator']['id'], 'marker_file' => $marker],
            ['action' => 'recall', 'user_id' => $author['id'], 'conversation_id' => $conversationId, 'seq' => 1, 'wait_marker_file' => $marker],
        ]);
        $blocked = array_filter($results, static fn (array $result): bool => !$result['ok']);
        $this->assertCount(1, $blocked, json_encode($results));
        $this->assertSame(ErrorCode::CONVERSATION_NOT_FOUND, reset($blocked)['code']);
        $this->assertNull(DB::table('messages')->where('conversation_id', $conversationId)->where('seq', 1)->value('recalled_at'), '拉黑先提交：撤回零写入');

        // 解除后撤回恢复可用；先撤回后亮相：控制消息与 SYSTEM_REVEAL 顺延共存
        $blockRow = DB::table('user_blocks')->where('blocker_user_id', $author['id'])->first();
        $this->blocks->unblock($author['id'], $blockRow->id);
        $this->recallViaHttp($author, $conversationId, 1, 200, ErrorCode::SUCCESS);

        $personaFixture = $this->makePersonaConversation();
        $author2 = $personaFixture['author'];
        $conversationId2 = $personaFixture['conversation']['id'];
        $this->sendViaHttp($author2, $conversationId2, ['client_msg_id' => 'reveal-race-base', 'body' => ['text' => '亮相竞争基准']]);
        $marker = $this->markerFile();
        $results = $this->runWorkers([
            ['action' => 'recall', 'user_id' => $author2['id'], 'conversation_id' => $conversationId2, 'seq' => 1, 'marker_file' => $marker],
            ['action' => 'reveal', 'user_id' => $author2['id'], 'conversation_id' => $conversationId2, 'wait_marker_file' => $marker],
        ]);
        foreach ($results as $result) {
            $this->assertTrue($result['ok'], json_encode($result));
        }
        $types = DB::table('messages')->where('conversation_id', $conversationId2)->orderBy('seq')->pluck('msg_type')->all();
        $this->assertSame(['TEXT', 'SYSTEM_RECALL', 'SYSTEM_REVEAL'], $types, json_encode($types));
        $this->assertSame('3', (string) DB::table('conversations')->where('id', $conversationId2)->value('last_seq'));
    }

    /** GET 一次并返回原始响应体（校验 JSON 对象形态用） */
    private function lastRawBody(string $path, string $token): string
    {
        return $this->kernel()->request('GET', $path, ['token' => $token])->rawBody();
    }

    /**
     * 撤回端点的便捷封装：断言 HTTP 状态与业务码，返回 data。
     */
    private function recallViaHttp(array $me, string $conversationId, int|string $seq, int $expectStatus, int $expectCode): array
    {
        $response = $this->kernel()->request('POST', "/v1/conversations/$conversationId/messages/$seq/recall", [
            'token' => $me['token'],
            'remoteIp' => '198.18.99.7',
            'rawBody' => '{}',
            'contentType' => 'application/json',
        ]);
        $this->assertSame($expectStatus, $response->status(), $response->rawBody());
        $body = $response->json();
        $this->assertSame($expectCode, (int) $body['code'], $response->rawBody());

        return $body['data'] ?? [];
    }
}
