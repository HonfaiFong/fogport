<?php

/**
 * Chat 并发测试的工作进程：独立连接 PostgreSQL / Redis，执行一个动作并输出一行 JSON。
 *
 * 由 ChatConcurrencyTest 通过 proc_open 并行拉起；输入来自环境变量 CHAT_WORKER_INPUT（JSON）。
 * 所有进程先等到 CHAT_WORKER_START_AT（Unix 微秒时间戳）再动手，保证真正同时竞争
 * 同一把用户对 PG 事务咨询锁（Safety lockUserPair，事务结束自动释放）。
 * 动作（action）：from-content / send / reveal / comment / block / unblock。
 * 输入可选 marker_file（动作提交后写入，作为锁屏障的完成标记）与
 * wait_marker_file（动手前等待屏障文件出现，用于钉死两种提交先后顺序）。
 */

declare(strict_types=1);

require dirname(__DIR__, 4) . '/vendor/autoload.php';

use app\exception\BusinessException;
use app\Modules\Chat\Enum\ConversationPreferenceField;
use app\Modules\Safety\Service\BlockService;
use app\Modules\Safety\Service\TargetRegistry;
use app\Modules\Can\Facade\CanChatFacade;
use app\Modules\Can\Service\CanService;
use app\Modules\Can\Service\CanPool;
use app\Modules\Can\Service\CommentService;
use app\Modules\Chat\Service\ChatRealtimeService;
use app\Modules\Chat\Service\ConversationService;
use app\Modules\Chat\Service\MessageService;
use app\Modules\Safety\Facade\SafetyFacade;
use app\Modules\Safety\Service\DeviceFingerprintService;
use app\Modules\Safety\Service\SensitiveWordFilter;
use app\support\Realtime\RealtimePusher;
use tests\Support\HttpKernel;
use tests\Support\IdentityTestApp;

IdentityTestApp::boot();
// 与 HttpKernel 同构的配置装载：日志写文件（stdout 保持纯 JSON）、容器可解析
Webman\Config::clear();
Webman\Config::load(dirname(__DIR__, 4) . '/config', ['route']);
$services = IdentityTestApp::services();
$safety = new SafetyFacade(
    new BlockService(new TargetRegistry([])),
    SensitiveWordFilter::fromConfig(['赌博']),
    new DeviceFingerprintService(HttpKernel::FINGERPRINT_SECRET),
);
$canChat = new CanChatFacade(new CanService($services['facade'], $safety, new CanPool($services['facade'], $safety, 200, 3, 604800, 5000, 120), HttpKernel::SCOPED_TOKEN_SECRET));
$realtime = new ChatRealtimeService(new RealtimePusher(), $safety, $services['facade']);
$conversations = new ConversationService($services['facade'], $safety, $canChat, $realtime);
// fixture 并发样例显式开启撤回写开关（生产默认 false，开关关闭契约不经多进程样例）
$messages = new MessageService($services['facade'], $safety, $conversations, $realtime, config('chat.recall_window_seconds'), true);
$comments = new CommentService($services['facade'], $safety, new CanService($services['facade'], $safety, new CanPool($services['facade'], $safety, 200, 3, 604800, 5000, 120), HttpKernel::SCOPED_TOKEN_SECRET), new CanPool($services['facade'], $safety, 200, 3, 604800, 5000, 120), HttpKernel::SCOPED_TOKEN_SECRET);
$blocks = new BlockService(new TargetRegistry([]));

$input = json_decode((string) getenv('CHAT_WORKER_INPUT'), true, 512, JSON_THROW_ON_ERROR);
$startAt = (float) getenv('CHAT_WORKER_START_AT');
while (microtime(true) < $startAt) {
    usleep(1000);
}

// 锁屏障：等待另一进程的完成标记（其事务已提交、用户对锁已释放）后再动手，钉死提交先后
$waitFile = $input['wait_marker_file'] ?? null;
if (is_string($waitFile) && $waitFile !== '') {
    $deadline = microtime(true) + 30;
    while (!is_file($waitFile)) {
        if (microtime(true) > $deadline) {
            fwrite(STDERR, "锁屏障等待超时：$waitFile\n");
            exit(1);
        }
        usleep(2000);
    }
}

try {
    $action = $input['action'];
    switch ($action) {
        case 'from-content':
            $result = ['created' => $conversations->fromContent(
                $input['user_id'],
                $input['source_type'] ?? 'CAN',
                $input['source_id'],
                $input['mode'] ?? 'REAL',
                $input['persona_id'] ?? null,
            )];
            break;
        case 'send':
            $result = $messages->sendText($input['user_id'], $input['conversation_id'], $input['client_msg_id'], $input['text']);
            break;
        case 'reveal':
            $messages->reveal($input['user_id'], $input['conversation_id']);
            $result = ['revealed' => true];
            break;
        case 'preferences':
            // 置顶 / 归档偏好（field: pinned|archived, value: bool），M10 并发竞争用
            $result = $conversations->updatePreference(
                $input['user_id'],
                $input['conversation_id'],
                ConversationPreferenceField::from($input['field']),
                (bool) $input['value'],
            );
            break;
        case 'read':
            $result = $messages->markRead($input['user_id'], $input['conversation_id'], (int) $input['last_read_seq']);
            break;
        case 'recall':
            $result = $messages->recall($input['user_id'], $input['conversation_id'], (int) $input['seq']);
            break;
        case 'comment':
            // 与建聊并发竞争：评论写路径 users → cans，验证两条路径锁序一致不交叉死锁
            $comment = $comments->postComment($input['user_id'], $input['can_id'], $input['text'], 'REAL', null);
            $result = ['comment' => $comment];
            break;
        case 'block':
            $result = ['block' => $blocks->blockUsersInternal($input['user_id'], $input['peer_id'], 'CAN', '并发拉黑')];
            break;
        case 'unblock':
            $blocks->unblock($input['user_id'], $input['block_id']);
            $result = ['unblocked' => true];
            break;
        default:
            throw new LogicException('未知 action');
    }
    $output = ['ok' => true, 'result' => $result];
} catch (BusinessException $e) {
    $output = ['ok' => false, 'code' => $e->getCode(), 'http' => $e->getHttpStatus()];
} catch (Throwable $e) {
    $output = ['ok' => false, 'error' => $e::class, 'message' => $e->getMessage()];
}

// 完成标记在动作返回后写入：DB::transaction 已返回即已提交，供屏障对端钉住顺序
$markerFile = $input['marker_file'] ?? null;
if (is_string($markerFile) && $markerFile !== '') {
    file_put_contents($markerFile, "done\n", LOCK_EX);
}

/** @noinspection PhpUnhandledExceptionInspection 编码失败应使测试工作进程失败。 */
echo json_encode($output, JSON_THROW_ON_ERROR), "\n";
