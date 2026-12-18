<?php

declare(strict_types=1);

namespace tests\Feature\Notification;

use app\exception\ErrorCode;
use app\Modules\Can\Model\Can;
use app\Modules\Can\Model\Comment;
use app\Modules\Can\Service\CommentService;
use app\Modules\Can\Service\LikeService;
use app\Modules\Identity\Service\TicketStore;
use app\Modules\Notification\Model\Notification;
use app\Modules\Notification\Service\NotificationService;
use app\support\UuidV7;
use Illuminate\Support\Facades\DB;
use JsonException;
use RuntimeException;
use support\Container;
use tests\Support\IdentityTestApp;
use tests\Support\InterceptLogs;
use Webman\Event\Event;

/**
 * 站内互动通知完整集成契约（真实 PostgreSQL + Redis + HttpKernel 路由 / 中间件 / 事件总线）：
 * 接收人矩阵、同账号分身自互动、幂等与重放、多进程并发点赞/已读与语句快照、
 * 事务回滚与写入异常隔离、可见性/拉黑/折叠/引用失效占位与恢复、账号注销契约、
 * 越权/伪造游标/零泄露、N+1 防护与同时间戳 keyset 翻页。
 */
final class NotificationApiTest extends NotificationTestCase
{
    public function testRecipientMatrixAndBasicFlow(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('noti-alice');
        $bob = $this->makeCanUser('noti-bob');
        $carol = $this->makeCanUser('noti-carol');

        // A 发罐，B 直接评论 → 仅 A 收到 CAN_COMMENTED
        $can = $this->createCanViaHttp($alice, ['content' => '深海秘密正文']);
        $bobComment = $this->commentViaHttp($bob, $can['id'], ['content' => 'B 的直接评论正文']);

        $aliceList = $this->listNotificationsViaHttp($alice);
        $this->assertCount(1, $aliceList['items']);
        $this->assertNull($aliceList['next_cursor']);
        $commentItem = $aliceList['items'][0];
        $this->assertSame(Notification::TYPE_CAN_COMMENTED, $commentItem['type']);
        $this->assertFalse($commentItem['is_read']);
        $this->assertTrue($commentItem['available']);
        $this->assertSame(['can_id' => $can['id'], 'comment_id' => $bobComment['id']], $commentItem['target']);
        $this->assertSame([], $this->listNotificationsViaHttp($bob)['items']);

        // A 可凭借通知 target 经真实 HTTP 打开原罐
        $canResp = $this->getRawResponse($alice, '/v1/cans/' . $commentItem['target']['can_id']);
        $this->assertSame(200, $canResp->status(), $canResp->rawBody());
        $this->assertSame($can['id'], $canResp->json()['data']['id']);

        // 列表读取不自动已读
        $this->assertSame(
            ['total' => 1, 'comments' => 1, 'replies' => 0, 'likes' => 0],
            $this->unreadCountViaHttp($alice),
        );

        // C 在 A 的罐下回复 B → 仅 B 收到 COMMENT_REPLIED，A 不额外收到提醒
        $carolReply = $this->commentViaHttp($carol, $can['id'], [
            'content' => 'C 回复 B 的正文',
            'reply_to_id' => $bobComment['id'],
        ]);
        $bobList = $this->listNotificationsViaHttp($bob);
        $this->assertCount(1, $bobList['items']);
        $this->assertSame(Notification::TYPE_COMMENT_REPLIED, $bobList['items'][0]['type']);
        $this->assertSame(['can_id' => $can['id'], 'comment_id' => $carolReply['id']], $bobList['items'][0]['target']);
        $this->assertCount(1, $this->listNotificationsViaHttp($alice)['items'], '楼内讨论不额外通知楼主');

        // 楼主 A 回复 B → B 收到一条 COMMENT_REPLIED，A 无新增
        $aliceReply = $this->commentViaHttp($alice, $can['id'], [
            'content' => '楼主回复 B',
            'reply_to_id' => $bobComment['id'],
        ]);
        $this->assertSame(2, $this->unreadCountViaHttp($bob)['replies']);
        $this->assertCount(1, $this->listNotificationsViaHttp($alice)['items']);

        // B 回复楼主 A 的评论 → A 仅新增一条 COMMENT_REPLIED（不会同时生成 CAN_COMMENTED）
        $bobReplyToOp = $this->commentViaHttp($bob, $can['id'], [
            'content' => 'B 回复楼主',
            'reply_to_id' => $aliceReply['id'],
        ]);
        $this->assertSame(
            ['total' => 2, 'comments' => 1, 'replies' => 1, 'likes' => 0],
            $this->unreadCountViaHttp($alice),
        );

        // B 共鸣 A 的罐头 → A 收到 CAN_LIKED（target 仅含 can_id，不暴露操作者）
        $this->likeViaHttp($bob, $can['id']);
        $this->assertSame(
            ['total' => 3, 'comments' => 1, 'replies' => 1, 'likes' => 1],
            $this->unreadCountViaHttp($alice),
        );

        $aliceItems = $this->listNotificationsViaHttp($alice)['items'];
        $this->assertCount(3, $aliceItems);
        $byType = [];
        foreach ($aliceItems as $item) {
            $byType[$item['type']] = $item;
            $this->assertNoSensitiveLeak($item, [$alice['id'], $bob['id'], $carol['id'], '深海秘密正文', 'B 的直接评论正文', 'B 回复楼主']);
        }
        $this->assertSame(['can_id' => $can['id']], $byType[Notification::TYPE_CAN_LIKED]['target']);
        $this->assertSame(['can_id' => $can['id'], 'comment_id' => $bobReplyToOp['id']], $byType[Notification::TYPE_COMMENT_REPLIED]['target']);

        // 单条标记已读后仅减少对应分类计数
        $this->markReadViaHttp($alice, [$commentItem['id']]);
        $this->assertSame(
            ['total' => 2, 'comments' => 0, 'replies' => 1, 'likes' => 1],
            $this->unreadCountViaHttp($alice),
        );
    }

    public function testSelfInteractionsProduceNoNotifications(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('self-alice');
        $bob = $this->makeCanUser('self-bob');
        $personaA = $this->personas->create($alice['id'], '雾中分身A', 'av-1', '平静');
        $personaB = $this->personas->create($bob['id'], '过客分身B', 'av-2', '开心');

        // REAL 自发自评自回复自赞
        $realCan = $this->createCanViaHttp($alice);
        $selfComment = $this->commentViaHttp($alice, $realCan['id']);
        $this->commentViaHttp($alice, $realCan['id'], ['reply_to_id' => $selfComment['id']]);
        $this->likeViaHttp($alice, $realCan['id']);

        // PERSONA 自发自评自回复自赞（底层 user_id 一致）；尝试切换同账号另一分身被单帖身份锁拒绝（409）且无通知
        $personaA2 = $this->personas->create($alice['id'], '雾中分身A2', 'av-3', '平静');
        $personaCan = $this->createCanViaHttp($alice, [
            'identity_mode' => 'PERSONA',
            'persona_id' => $personaA['id'],
        ]);
        $this->commentViaHttp($alice, $personaCan['id'], [
            'identity_mode' => 'PERSONA',
            'persona_id' => $personaA2['id'],
        ], 409);
        $personaComment = $this->commentViaHttp($alice, $personaCan['id'], [
            'identity_mode' => 'PERSONA',
            'persona_id' => $personaA['id'],
        ]);
        $this->commentViaHttp($alice, $personaCan['id'], [
            'identity_mode' => 'PERSONA',
            'persona_id' => $personaA['id'],
            'reply_to_id' => $personaComment['id'],
        ]);
        $this->likeViaHttp($alice, $personaCan['id']);

        $this->assertSame(0, DB::table('notifications')->count(), '自评/自回复/自赞（含分身）均不生成通知');

        // B 在 A 的罐下以分身评论（A 收到 1 条 CAN_COMMENTED），随后 B 回复自己 → 不通知 B，也不降级通知 A
        $bobComment = $this->commentViaHttp($bob, $realCan['id'], [
            'identity_mode' => 'PERSONA',
            'persona_id' => $personaB['id'],
        ]);
        $this->assertSame(1, $this->unreadCountViaHttp($alice)['total']);

        $this->commentViaHttp($bob, $realCan['id'], [
            'identity_mode' => 'PERSONA',
            'persona_id' => $personaB['id'],
            'reply_to_id' => $bobComment['id'],
        ]);
        $this->assertSame(0, $this->unreadCountViaHttp($bob)['total'], '回复自己不通知自己');
        $this->assertSame(1, $this->unreadCountViaHttp($alice)['total'], '回复自己不降级通知楼主');

        // 服务边界防线：recordLiked 传入相同 recipient 与 actor 直接忽略
        $this->assertNull(Container::get(NotificationService::class)->recordLiked($alice['id'], $realCan['id'], $alice['id']));
    }

    public function testIdempotencyReplayUnlikeRelikeAndConcurrentLike(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('idem-alice');
        $bob = $this->makeCanUser('idem-bob');
        $carol = $this->makeCanUser('idem-carol');
        $can = $this->createCanViaHttp($alice);

        // 首次共鸣落库 1 条；取消共鸣不撤销历史记录；重赞不再重复落库
        $this->likeViaHttp($bob, $can['id']);
        $items = $this->listNotificationsViaHttp($alice)['items'];
        $this->assertCount(1, $items);
        $likeNotiId = $items[0]['id'];

        $this->unlikeViaHttp($bob, $can['id']);
        $this->assertCount(1, $this->listNotificationsViaHttp($alice)['items'], '取消共鸣不撤销历史通知');

        $this->flushNotificationQueue();
        $this->likeViaHttp($bob, $can['id']);
        $this->assertSame(1, DB::table('notifications')->where('user_id', $alice['id'])->count());
        $this->assertSame([], $this->queuedNotificationJobs(), '再次共鸣幂等命中不重复投递提醒');

        // 标为已读后再取消/重赞、重复触发监听事件：依然 1 行且 is_read 不反弹
        $this->markReadViaHttp($alice, [$likeNotiId]);
        $this->assertSame(0, $this->unreadCountViaHttp($alice)['total']);

        $this->unlikeViaHttp($bob, $can['id']);
        $this->likeViaHttp($bob, $can['id']);
        Event::emit('can.liked', [
            'recipient_id' => $alice['id'],
            'can_id' => $can['id'],
            'actor_id' => $bob['id'],
        ]);
        $this->assertSame(1, DB::table('notifications')->where('user_id', $alice['id'])->count());
        $this->assertSame(0, $this->unreadCountViaHttp($alice)['total'], '已读后重放不回退未读状态');

        // 评论与回复共用 comment: 去重命名空间，同一 commentId 重复监听不会生成第二条
        $bobComment = $this->commentViaHttp($bob, $can['id']);
        $commentNotiId = (string) DB::table('notifications')
            ->where('user_id', $alice['id'])
            ->where('dedupe_key', 'comment:' . $bobComment['id'])
            ->value('id');
        $this->markReadViaHttp($alice, [$commentNotiId]);

        Event::emit('can.commented', [
            'recipient_id' => $alice['id'],
            'can_id' => $can['id'],
            'comment_id' => $bobComment['id'],
        ]);
        $this->assertNull(Container::get(NotificationService::class)->recordReplied(
            $alice['id'],
            $can['id'],
            $bobComment['id'],
            UuidV7::generate(),
        ), 'comment: 去重命名空间防止同一评论生成两条通知');
        $this->assertTrue((bool) DB::table('notifications')->where('id', $commentNotiId)->value('is_read'));

        // 多进程真实并发点赞同一罐头（carol 4 进程并发）：恰好 1 条通知行、无报错
        $this->flushNotificationQueue();
        $results = $this->runNotificationWorkers(array_map(static fn (): array => [
            'action' => 'like',
            'user_id' => $carol['id'],
            'can_id' => $can['id'],
        ], range(1, 4)));

        foreach ($results as $result) {
            $this->assertTrue($result['ok'], '并发点赞必须成功：' . json_encode($result));
        }
        $this->assertSame(
            1,
            DB::table('notifications')
                ->where('user_id', $alice['id'])
                ->where('dedupe_key', 'like:' . $can['id'] . ':' . $carol['id'])
                ->count(),
            '并发点赞仅落库 1 条通知',
        );
        $this->assertSame(2, (int) DB::table('cans')->where('id', $can['id'])->value('like_count'));
    }

    public function testTransactionRollbackAndNotificationWriteFailureIsolation(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('tx-alice');
        $bob = $this->makeCanUser('tx-bob');
        $can = $this->createCanViaHttp($alice);

        // 外层事务回滚：评论与点赞的 afterCommit 不触发，零通知行、零队列任务
        $this->flushNotificationQueue();
        try {
            DB::transaction(static function () use ($bob, $can): void {
                Container::get(CommentService::class)->postComment($bob['id'], $can['id'], '回滚评论', 'REAL', null, null);
                Container::get(LikeService::class)->like($bob['id'], $can['id']);
                throw new RuntimeException('force rollback');
            });
            $this->fail('外层事务应回滚');
        } catch (RuntimeException $e) {
            $this->assertSame('force rollback', $e->getMessage());
        }
        $this->assertSame(0, DB::table('notifications')->count(), '事务回滚后无通知落库');
        $this->assertSame([], $this->queuedNotificationJobs(), '事务回滚后无队列任务');

        $poolScoreBefore = IdentityTestApp::redis()->command('zscore', ['sea:pool:1', $can['id']]);
        $this->assertNotFalse($poolScoreBefore);

        // 模拟通知写入异常（PG 触发器强制抛错）：原评论与捞罐池投影仍正常提交，日志脱敏无身份/正文泄露
        $logs = InterceptLogs::default();
        $logs->clear();
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION test_fail_notification_insert() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'simulated notification failure';
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER trg_test_fail_notification_insert
            BEFORE INSERT ON notifications
            FOR EACH ROW EXECUTE FUNCTION test_fail_notification_insert();
        SQL);
        try {
            $comment = $this->commentViaHttp($bob, $can['id'], ['content' => '绝不能进通知错误日志的敏感正文']);
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_test_fail_notification_insert ON notifications; DROP FUNCTION IF EXISTS test_fail_notification_insert();');
        }

        // 原评论已提交，reply_count 与捞罐池投影仍正常完成（分数因回复数增加而更新）
        $this->assertSame(1, DB::table('comments')->where('id', $comment['id'])->count());
        $this->assertSame(1, (int) DB::table('cans')->where('id', $can['id'])->value('reply_count'));
        $poolScoreAfter = IdentityTestApp::redis()->command('zscore', ['sea:pool:1', $can['id']]);
        $this->assertNotFalse($poolScoreAfter, '通知写入异常不得中断同事务提交后的捞罐池投影');
        $this->assertLessThan((float) $poolScoreBefore, (float) $poolScoreAfter, '捞罐池投影已按新回复数重算分数');
        $this->assertSame(0, DB::table('notifications')->count());

        // 核验告警日志严格脱敏：仅事件名、trace_id、异常类名，无用户 ID / 去重键 / 正文
        $warningRecords = array_values(array_filter(
            $logs->getRecords(),
            static fn (array $r): bool => ($r['message'] ?? null) === '站内通知落库失败',
        ));
        $this->assertCount(1, $warningRecords);
        $context = $warningRecords[0]['context'];
        $this->assertSame(['event', 'trace_id', 'exception'], array_keys($context));
        $this->assertSame('can.commented', $context['event']);
        $this->assertNotSame('', $context['exception']);
        $serialized = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        foreach ([$alice['id'], $bob['id'], $can['id'], $comment['id'], '绝不能进通知错误日志的敏感正文', 'comment:'] as $secret) {
            $this->assertStringNotContainsString($secret, $serialized);
        }
    }

    public function testVisibilityBlockDeleteShadowHiddenFoldReplyTargetAndRecovery(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('vis-alice');
        $bob = $this->makeCanUser('vis-bob');
        $carol = $this->makeCanUser('vis-carol');

        $can = $this->createCanViaHttp($alice);
        $bobComment = $this->commentViaHttp($bob, $can['id'], ['content' => 'B 评论']);
        $carolReply = $this->commentViaHttp($carol, $can['id'], ['content' => 'C 回复 B', 'reply_to_id' => $bobComment['id']]);
        $this->likeViaHttp($bob, $can['id']);

        // 1) 双向拉黑（任一方向）：A 拉黑 B → A 看到的 B 评论与点赞均变为 UNAVAILABLE，未读计数保留原始分类且支持标已读
        $blockAB = $this->blocks->blockUsersInternal($alice['id'], $bob['id'], 'CAN', '测试拉黑');
        $aliceItems = $this->listNotificationsViaHttp($alice)['items'];
        $this->assertCount(2, $aliceItems);
        foreach ($aliceItems as $item) {
            $this->assertSame(Notification::TYPE_UNAVAILABLE, $item['type']);
            $this->assertFalse($item['available']);
            $this->assertArrayNotHasKey('target', $item);
            $this->assertFalse($item['is_read']);
            $this->assertNoSensitiveLeak($item, [$alice['id'], $bob['id'], $can['id'], $bobComment['id']]);
        }
        $this->assertSame(
            ['total' => 2, 'comments' => 1, 'replies' => 0, 'likes' => 1],
            $this->unreadCountViaHttp($alice),
            '失效占位仍按原始类型计入未读数',
        );

        // 同时 A 拉黑 B 使罐头对 B 不可见 → B 收到的 C 回复也变为 UNAVAILABLE
        $bobItems = $this->listNotificationsViaHttp($bob)['items'];
        $this->assertCount(1, $bobItems);
        $this->assertSame(Notification::TYPE_UNAVAILABLE, $bobItems[0]['type']);
        $this->assertFalse($bobItems[0]['available']);

        // 失效项仍允许标记已读，标记后保持已读并在解除拉黑后恢复展示且保留已读状态
        $firstUnavailableId = $aliceItems[0]['id'];
        $this->markReadViaHttp($alice, [$firstUnavailableId]);
        $this->assertSame(1, $this->unreadCountViaHttp($alice)['total']);

        $this->blocks->unblock($alice['id'], $blockAB['id']);
        $recoveredAlice = array_column($this->listNotificationsViaHttp($alice)['items'], null, 'id');
        $this->assertTrue($recoveredAlice[$firstUnavailableId]['available'], '解除拉黑恢复正常展示');
        $this->assertTrue($recoveredAlice[$firstUnavailableId]['is_read'], '恢复展示时保留原有已读状态');
        $this->assertTrue($this->listNotificationsViaHttp($bob)['items'][0]['available']);

        // 反向拉黑（C 拉黑 B）→ B 看到的 C 回复变 UNAVAILABLE，解除恢复
        $blockCB = $this->blocks->blockUsersInternal($carol['id'], $bob['id'], 'COMMENT', '反向拉黑');
        $this->assertFalse($this->listNotificationsViaHttp($bob)['items'][0]['available']);
        $this->blocks->unblock($carol['id'], $blockCB['id']);
        $this->assertTrue($this->listNotificationsViaHttp($bob)['items'][0]['available']);

        // 2) 罐头暗隐藏（SHADOW_HIDDEN）：罐头作者 A 仍可见，非作者 B 的回复通知变 UNAVAILABLE；恢复 PUBLIC 后恢复
        $this->setVisibility($can['id'], Can::VISIBILITY_SHADOW_HIDDEN);
        foreach ($this->listNotificationsViaHttp($alice)['items'] as $item) {
            $this->assertTrue($item['available'], '罐头作者仍可见自己的暗隐藏罐头通知');
        }
        $this->assertFalse($this->listNotificationsViaHttp($bob)['items'][0]['available'], '非作者不可见暗隐藏罐头的回复通知');
        $this->setVisibility($can['id'], Can::VISIBILITY_PUBLIC);
        $this->assertTrue($this->listNotificationsViaHttp($bob)['items'][0]['available']);

        // 3) 评论折叠（FOLDED）：回复评论折叠 → B 收到 UNAVAILABLE；被引用评论折叠 → 引用失效也变 UNAVAILABLE
        DB::table('comments')->where('id', $carolReply['id'])->update(['status' => Comment::STATUS_FOLDED]);
        $this->assertFalse($this->listNotificationsViaHttp($bob)['items'][0]['available'], '回复评论折叠后变占位');
        DB::table('comments')->where('id', $carolReply['id'])->update(['status' => Comment::STATUS_NORMAL]);
        $this->assertTrue($this->listNotificationsViaHttp($bob)['items'][0]['available']);

        DB::table('comments')->where('id', $bobComment['id'])->update(['status' => Comment::STATUS_FOLDED]);
        $this->assertFalse($this->listNotificationsViaHttp($bob)['items'][0]['available'], '被引用评论折叠导致引用失效变占位');
        $aliceByType = array_column($this->listNotificationsViaHttp($alice)['items'], null, 'type');
        $this->assertArrayHasKey(Notification::TYPE_UNAVAILABLE, $aliceByType, 'B 的评论折叠后 A 的 CAN_COMMENTED 变占位');
        $this->assertArrayHasKey(Notification::TYPE_CAN_LIKED, $aliceByType, 'B 的点赞通知不受其评论折叠影响');
        DB::table('comments')->where('id', $bobComment['id'])->update(['status' => Comment::STATUS_NORMAL]);

        // 4) 罐头删除（DELETED）：对所有人（含作者 A）不可见，全部变 UNAVAILABLE
        $this->setVisibility($can['id'], Can::VISIBILITY_DELETED);
        foreach ($this->listNotificationsViaHttp($alice)['items'] as $item) {
            $this->assertSame(Notification::TYPE_UNAVAILABLE, $item['type']);
            $this->assertFalse($item['available']);
        }
        $this->assertFalse($this->listNotificationsViaHttp($bob)['items'][0]['available']);
    }

    public function testAccountDeletionContractForRecipientAndActor(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('del-alice');
        $bob = $this->makeCanUser('del-bob');
        $carol = $this->makeCanUser('del-carol');

        $can = $this->createCanViaHttp($alice);
        $bobComment = $this->commentViaHttp($bob, $can['id'], ['content' => 'B 注销前的评论']);
        $this->likeViaHttp($bob, $can['id']);
        $carolReply = $this->commentViaHttp($carol, $can['id'], ['content' => 'C 回复 B', 'reply_to_id' => $bobComment['id']]);

        // 1) 互动方 B 注销账号（走真实 AccountDeletionService::delete）
        $bobSid = $this->sidOf($bob['session']);
        $bobReauth = $this->reauthTicket($bob['session'], 'wechat', 'del-bob', TicketStore::ACTION_DELETE);
        $this->account->delete($bob['id'], $bobSid, $bobReauth);
        $this->expireDeletionPeriod();

        // 本人注销后所有通知 HTTP 接口返回 401
        $this->assertSame(401, $this->getRawResponse($bob, '/v1/notifications')->status());
        $this->assertSame(401, $this->getRawResponse($bob, '/v1/notifications/unread-count')->status());
        $this->markReadViaHttp($bob, [UuidV7::generate()], 401);
        $this->markAllReadViaHttp($bob, 401);

        // 他人 A 查看来自已注销用户 B 的通知：遵循 Can 现行可见性契约，历史罐头与评论仍保留可跳转
        $aliceItems = $this->listNotificationsViaHttp($alice)['items'];
        $this->assertCount(2, $aliceItems);
        foreach ($aliceItems as $item) {
            $this->assertTrue($item['available'], '互动方注销后原罐头与评论仍可见，通知保持可跳转');
            $this->assertNotSame(Notification::TYPE_UNAVAILABLE, $item['type']);
        }
        // A 仍可经 Can 详情接口打开原罐与评论
        $commentsResp = $this->getRawResponse($alice, "/v1/cans/{$can['id']}/comments");
        $this->assertSame(200, $commentsResp->status(), $commentsResp->rawBody());

        // 互动方 C 注销后，若有活跃用户（此处建 D）收过 C 的回复也仍保留可跳转
        $dave = $this->makeCanUser('del-dave');
        $daveComment = $this->commentViaHttp($dave, $can['id']);
        $carolReplyToDave = $this->commentViaHttp($carol, $can['id'], ['reply_to_id' => $daveComment['id']]);
        $carolSid = $this->sidOf($carol['session']);
        $carolReauth = $this->reauthTicket($carol['session'], 'wechat', 'del-carol', TicketStore::ACTION_DELETE);
        $this->account->delete($carol['id'], $carolSid, $carolReauth);
        $this->expireDeletionPeriod();

        $daveItems = $this->listNotificationsViaHttp($dave)['items'];
        $this->assertCount(1, $daveItems);
        $this->assertTrue($daveItems[0]['available']);
        $this->assertSame(['can_id' => $can['id'], 'comment_id' => $carolReplyToDave['id']], $daveItems[0]['target']);
        $this->assertNotSame('', $carolReply['id']);
    }

    public function testAuthBoundaryValidationCrossUserReadAndForgedCursor(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('auth-alice');
        $bob = $this->makeCanUser('auth-bob');

        // 未登录访问 4 个端点均 401
        foreach ([
            ['GET', '/v1/notifications', []],
            ['GET', '/v1/notifications/unread-count', []],
            ['POST', '/v1/notifications/read', ['json' => ['ids' => [UuidV7::generate()]]]],
            ['POST', '/v1/notifications/read-all', ['rawBody' => '{}', 'contentType' => 'application/json']],
        ] as [$method, $path, $opts]) {
            $resp = $this->kernel()->request($method, $path, $opts);
            $this->assertSame(401, $resp->status(), "$method $path 应要求登录");
        }

        // 严格参数白名单：拒绝 user_id 及非法 limit / ids / read-all 非空体
        $badRequests = [
            ['GET', '/v1/notifications?user_id=' . $alice['id'], ['token' => $alice['token']]],
            ['GET', '/v1/notifications?limit=0', ['token' => $alice['token']]],
            ['GET', '/v1/notifications?limit=51', ['token' => $alice['token']]],
            ['GET', '/v1/notifications?limit=abc', ['token' => $alice['token']]],
            ['GET', '/v1/notifications/unread-count?user_id=' . $alice['id'], ['token' => $alice['token']]],
            ['POST', '/v1/notifications/read', ['token' => $alice['token'], 'json' => ['ids' => []]]],
            ['POST', '/v1/notifications/read', ['token' => $alice['token'], 'json' => ['ids' => ['not-a-uuid']]]],
            ['POST', '/v1/notifications/read', ['token' => $alice['token'], 'json' => ['ids' => [UuidV7::generate()], 'user_id' => $bob['id']]]],
            ['POST', '/v1/notifications/read', ['token' => $alice['token'], 'json' => ['ids' => array_map(static fn (): string => UuidV7::generate(), range(1, 101))]]],
            ['POST', '/v1/notifications/read-all', ['token' => $alice['token'], 'json' => ['user_id' => $bob['id']]]],
        ];
        foreach ($badRequests as [$method, $path, $opts]) {
            $resp = $this->kernel()->request($method, $path, $opts);
            $this->assertSame(400, $resp->status(), "$method $path 应返回 400: " . $resp->rawBody());
            $this->assertSame(ErrorCode::INVALID_PARAM, $resp->json()['code']);
        }

        // 制造 2 条 A 的通知与 1 条 B 的通知
        $canA = $this->createCanViaHttp($alice);
        $this->commentViaHttp($bob, $canA['id']);
        $this->likeViaHttp($bob, $canA['id']);
        $canB = $this->createCanViaHttp($bob);
        $this->likeViaHttp($alice, $canB['id']);

        $alicePage1 = $this->listNotificationsViaHttp($alice, 'limit=1');
        $cursor = $alicePage1['next_cursor'];
        $this->assertIsString($cursor);

        // 游标不得携带明文 user_id
        $decodedCursor = base64_decode(strtr($cursor, '-_', '+/'), true);
        $this->assertIsString($decodedCursor);
        $this->assertStringNotContainsString($alice['id'], $decodedCursor);
        $this->assertStringNotContainsString(strtolower($alice['id']), strtolower($decodedCursor));

        // 跨用户复用游标与伪造游标均 400
        $crossResp = $this->getRawResponse($bob, '/v1/notifications?cursor=' . urlencode($cursor));
        $this->assertSame(400, $crossResp->status(), '跨用户复用游标应被拒绝');
        $forgedResp = $this->getRawResponse($alice, '/v1/notifications?cursor=not-a-valid-cursor');
        $this->assertSame(400, $forgedResp->status(), '伪造游标应被拒绝');

        // 批量已读混合他人 ID、未知 ID 与重复本人 ID：返回 200 {}，仅更新本人记录，绝不修改对方记录
        $aliceNotiId = $alicePage1['items'][0]['id'];
        $bobNotiId = $this->listNotificationsViaHttp($bob)['items'][0]['id'];
        $this->markReadViaHttp($bob, [$aliceNotiId, UuidV7::generate(), $bobNotiId, $bobNotiId]);

        $this->assertSame(0, $this->unreadCountViaHttp($bob)['total'], 'B 自己的通知应被标为已读');
        $this->assertSame(2, $this->unreadCountViaHttp($alice)['total'], '混合他人 ID 不得修改 A 的通知状态');

        // POST 端点同样严格拒绝未声明 URL 查询参数（携带合法请求体与本人未读记录时返回 400 且未读状态不变）
        $readQueryResp = $this->kernel()->request('POST', '/v1/notifications/read?user_id=' . $bob['id'], [
            'token' => $alice['token'],
            'remoteIp' => '198.18.99.7',
            'json' => ['ids' => [$aliceNotiId]],
        ]);
        $this->assertSame(400, $readQueryResp->status(), 'POST /read 附带未知查询参数应返回 400: ' . $readQueryResp->rawBody());
        $this->assertSame(ErrorCode::INVALID_PARAM, $readQueryResp->json()['code']);
        $this->assertFalse((bool) DB::table('notifications')->where('id', $aliceNotiId)->value('is_read'));
        $this->assertSame(2, $this->unreadCountViaHttp($alice)['total']);

        $readAllQueryResp = $this->kernel()->request('POST', '/v1/notifications/read-all?user_id=' . $bob['id'], [
            'token' => $alice['token'],
            'remoteIp' => '198.18.99.7',
            'rawBody' => '{}',
            'contentType' => 'application/json',
        ]);
        $this->assertSame(400, $readAllQueryResp->status(), 'POST /read-all 附带未知查询参数应返回 400: ' . $readAllQueryResp->rawBody());
        $this->assertSame(ErrorCode::INVALID_PARAM, $readAllQueryResp->json()['code']);
        $this->assertSame(2, $this->unreadCountViaHttp($alice)['total'], 'POST /read-all 拒绝未知查询参数时未读状态不变');
    }

    public function testListQueryCountConstantBetweenOneAndTwentyNotifications(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('n1-alice');
        $bob = $this->makeCanUser('n1-bob');
        $carol = $this->makeCanUser('n1-carol');

        $can1 = $this->createCanViaHttp($alice);
        $this->commentViaHttp($bob, $can1['id']);

        // 1 条通知时的列表查询数
        $countOne = $this->measureListQueries($alice);
        $this->assertCount(1, $this->listNotificationsViaHttp($alice)['items']);

        // 补齐到 20 条混合通知（评论 / 回复 / 共鸣跨多条罐头），避免触发发帖/评论限流
        $this->flushCanRateLimits([$alice['id'], $bob['id'], $carol['id']], 'can');
        $this->flushCanRateLimits([$alice['id'], $bob['id'], $carol['id']], 'comment');
        $this->flushCanRateLimits([$alice['id'], $bob['id'], $carol['id']], 'like');
        for ($i = 0; $i < 6; $i++) {
            $can = $this->createCanViaHttp($alice, ['content' => "N+1 罐头 $i"]);
            $cBob = $this->commentViaHttp($bob, $can['id']);
            $cAlice = $this->commentViaHttp($alice, $can['id'], ['reply_to_id' => $cBob['id']]);
            $this->commentViaHttp($carol, $can['id'], ['reply_to_id' => $cAlice['id']]);
            $this->likeViaHttp($bob, $can['id']);
            $this->flushCanRateLimits([$alice['id'], $bob['id'], $carol['id']], 'can');
            $this->flushCanRateLimits([$alice['id'], $bob['id'], $carol['id']], 'comment');
            $this->flushCanRateLimits([$alice['id'], $bob['id'], $carol['id']], 'like');
        }
        // 再加 1 条凑满 20 条（1 + 6*3 + 1 = 20）
        $this->likeViaHttp($carol, $can1['id']);
        $this->assertCount(20, $this->listNotificationsViaHttp($alice, 'limit=20')['items']);

        $countTwenty = $this->measureListQueries($alice, 'limit=20');
        $this->assertSame($countOne, $countTwenty, '1 条与 20 条通知的 SQL 查询次数必须完全一致，零 N+1');
        $this->assertLessThanOrEqual(6, $countTwenty, '列表整页查询次数应有界（认证 2 次 + 通知列表 1 次 + 批量拉黑/罐头/评论 3 次）');
    }

    public function testSameTimestampKeysetPaginationAndInsertDuringPaging(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('page-alice');
        $bob = $this->makeCanUser('page-bob');
        $can = $this->createCanViaHttp($alice);

        // 构造 7 条完全相同微秒时间戳的通知，验证 (created_at DESC, id DESC) 跨页无重复无遗漏
        $sameTs = '2026-12-14 08:00:00.123456+00';
        $insertedIds = [];
        for ($i = 0; $i < 7; $i++) {
            $id = UuidV7::generate();
            $insertedIds[] = $id;
            DB::table('notifications')->insert([
                'id' => $id,
                'user_id' => $alice['id'],
                'type' => Notification::TYPE_CAN_LIKED,
                'dedupe_key' => "same-ts-$i",
                'payload' => json_encode(['can_id' => $can['id'], 'actor_id' => $bob['id']], JSON_THROW_ON_ERROR),
                'is_read' => false,
                'created_at' => $sameTs,
            ]);
        }
        $expectedOrder = $insertedIds;
        rsort($expectedOrder, SORT_STRING);

        $page1 = $this->listNotificationsViaHttp($alice, 'limit=3');
        $this->assertCount(3, $page1['items']);
        $this->assertIsString($page1['next_cursor']);

        // 翻页过程中插入一条更新的通知：后续页按旧游标无重复遗漏，刷新首屏立即可见新记录
        $newerId = UuidV7::generate();
        DB::table('notifications')->insert([
            'id' => $newerId,
            'user_id' => $alice['id'],
            'type' => Notification::TYPE_CAN_LIKED,
            'dedupe_key' => 'newer-during-paging',
            'payload' => json_encode(['can_id' => $can['id'], 'actor_id' => $bob['id']], JSON_THROW_ON_ERROR),
            'is_read' => false,
            'created_at' => '2026-12-14 08:01:00.000000+00',
        ]);

        $page2 = $this->listNotificationsViaHttp($alice, 'limit=3&cursor=' . urlencode($page1['next_cursor']));
        $this->assertCount(3, $page2['items']);
        $this->assertIsString($page2['next_cursor']);

        $page3 = $this->listNotificationsViaHttp($alice, 'limit=3&cursor=' . urlencode($page2['next_cursor']));
        $this->assertCount(1, $page3['items']);
        $this->assertNull($page3['next_cursor']);

        $collected = array_merge(
            array_column($page1['items'], 'id'),
            array_column($page2['items'], 'id'),
            array_column($page3['items'], 'id'),
        );
        $this->assertSame($expectedOrder, $collected, '相同时间戳跨页严格按 id DESC 无重复无遗漏');

        // 刷新首屏可见翻页中途新插入的通知
        $refreshed = $this->listNotificationsViaHttp($alice, 'limit=3');
        $this->assertSame($newerId, $refreshed['items'][0]['id']);
    }

    public function testConcurrentReadAllAndSnapshotIsolation(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('conc-alice');
        $bob = $this->makeCanUser('conc-bob');
        $can = $this->createCanViaHttp($alice);

        $n1 = UuidV7::generate();
        $n2 = UuidV7::generate();
        foreach ([$n1 => 'k1', $n2 => 'k2'] as $id => $key) {
            DB::table('notifications')->insert([
                'id' => $id,
                'user_id' => $alice['id'],
                'type' => Notification::TYPE_CAN_LIKED,
                'dedupe_key' => $key,
                'payload' => json_encode(['can_id' => $can['id'], 'actor_id' => $bob['id']], JSON_THROW_ON_ERROR),
                'is_read' => false,
                'created_at' => '2026-12-14 08:00:00.000000+00',
            ]);
        }

        // 1) 并发已读（read-all）语句快照隔离：锁住 n1 使 read-all 的 UPDATE 阻塞于语句快照之后，
        //    期间新提交的 n3 不在语句快照内，必须保持未读。
        $dbCfg = IdentityTestApp::database();
        $this->assertNotNull($dbCfg);
        $locker = new \PDO(
            sprintf('pgsql:host=%s;port=%d;dbname=%s', $dbCfg['host'], $dbCfg['port'], $dbCfg['database']),
            $dbCfg['username'],
            $dbCfg['password'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $locker->beginTransaction();
        $stmt = $locker->prepare('SELECT id FROM notifications WHERE id = ? FOR UPDATE');
        $stmt->execute([$n1]);
        $stmt->fetch();

        $worker = __DIR__ . '/fixtures/notification-worker.php';
        $env = getenv();
        $env['NOTIFICATION_WORKER_START_AT'] = sprintf('%.6F', microtime(true));
        $env['NOTIFICATION_WORKER_JOB'] = json_encode(['action' => 'read_all', 'user_id' => $alice['id']], JSON_THROW_ON_ERROR);
        $proc = proc_open(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($worker),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 4),
            $env,
        );
        $this->assertIsResource($proc);

        try {
            // 等待 worker 的 UPDATE 真正进入行锁等待（证明其 READ COMMITTED 语句快照已拍下）
            $waiting = false;
            $deadline = microtime(true) + 5.0;
            while (microtime(true) < $deadline) {
                $cnt = (int) DB::selectOne(
                    "SELECT COUNT(*) AS c FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock' AND query LIKE '%notifications%' AND pid <> pg_backend_pid()",
                )->c;
                if ($cnt > 0) {
                    $waiting = true;
                    break;
                }
                usleep(20_000);
            }
            $this->assertTrue($waiting, 'read-all 工作进程应阻塞在 n1 行锁上');

            // 在快照之后新提交一条通知 n3
            $n3 = UuidV7::generate();
            DB::table('notifications')->insert([
                'id' => $n3,
                'user_id' => $alice['id'],
                'type' => Notification::TYPE_CAN_LIKED,
                'dedupe_key' => 'k3-after-snapshot',
                'payload' => json_encode(['can_id' => $can['id'], 'actor_id' => $bob['id']], JSON_THROW_ON_ERROR),
                'is_read' => false,
                'created_at' => '2026-12-14 08:05:00.000000+00',
            ]);
        } finally {
            $locker->commit();
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($proc), "read-all 工作进程失败：$stderr");
        $this->assertTrue(json_decode((string) $stdout, true, 512, JSON_THROW_ON_ERROR)['ok']);

        $this->assertTrue((bool) DB::table('notifications')->where('id', $n1)->value('is_read'));
        $this->assertTrue((bool) DB::table('notifications')->where('id', $n2)->value('is_read'));
        $this->assertFalse((bool) DB::table('notifications')->where('id', $n3)->value('is_read'), 'read-all 语句快照后新提交的通知必须保持未读');

        // 2) 两端同时 mark_read 同一条未读记录 n3：仅一方命中 WHERE is_read = false，最多投递 1 个实时任务
        $this->flushNotificationQueue();
        $results = $this->runNotificationWorkers([
            ['action' => 'mark_read', 'user_id' => $alice['id'], 'ids' => [$n3]],
            ['action' => 'mark_read', 'user_id' => $alice['id'], 'ids' => [$n3]],
        ]);
        foreach ($results as $result) {
            $this->assertTrue($result['ok'], json_encode($result));
        }
        $this->assertTrue((bool) DB::table('notifications')->where('id', $n3)->value('is_read'));
        $this->assertCount(1, $this->queuedNotificationJobs(), '并发已读同一记录仅改变状态的一方投递刷新任务');
    }

    private function measureListQueries(array $user, string $query = ''): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->listNotificationsViaHttp($user, $query);

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    /**
     * 断言列表项出站结构符合白名单且绝不泄露内部字段、操作者 ID 或正文。
     *
     * @param list<string> $forbiddenSubstrings
     */
    private function assertNoSensitiveLeak(array $item, array $forbiddenSubstrings): void
    {
        foreach (['user_id', 'actor_id', 'dedupe_key', 'payload', 'reply_to_id'] as $forbiddenKey) {
            $this->assertArrayNotHasKey($forbiddenKey, $item);
            if (isset($item['target']) && is_array($item['target'])) {
                $this->assertArrayNotHasKey($forbiddenKey, $item['target']);
            }
        }
        $encoded = json_encode($item, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        foreach ($forbiddenSubstrings as $secret) {
            $this->assertStringNotContainsString($secret, $encoded);
            $this->assertStringNotContainsString(strtolower($secret), strtolower($encoded));
        }
    }

    /**
     * 并行拉起独立进程执行 notification-worker.php。
     *
     * @param list<array<string, mixed>> $jobs
     * @return list<array<string, mixed>>
     * @throws JsonException
     */
    private function runNotificationWorkers(array $jobs): array
    {
        $worker = __DIR__ . '/fixtures/notification-worker.php';
        $environment = getenv();
        $environment['NOTIFICATION_WORKER_START_AT'] = sprintf('%.6F', microtime(true) + 1.0);

        $processes = [];
        foreach ($jobs as $job) {
            $environment['NOTIFICATION_WORKER_JOB'] = json_encode($job, JSON_THROW_ON_ERROR);
            $processes[] = [
                proc_open(
                    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($worker),
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    dirname(__DIR__, 4),
                    $environment,
                ),
                $pipes,
            ];
        }

        $results = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "通知并发工作进程异常退出：$stderr");
            $results[] = json_decode((string) $stdout, true, 512, JSON_THROW_ON_ERROR);
        }

        return $results;
    }
}
