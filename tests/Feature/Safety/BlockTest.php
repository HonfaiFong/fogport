<?php

declare(strict_types=1);

namespace tests\Feature\Safety;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Identity\Service\TicketStore;
use app\Modules\Safety\Service\BlockService;
use app\Modules\Safety\Service\TargetRegistry;
use app\support\UuidV7;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use tests\Support\IdentityTestApp;
use tests\Support\StubTargetResolver;

/**
 * 穿透马甲拉黑：载体白名单、解析失败、自拉黑、重复拉黑、双向判定、
 * 拉黑 / 解除后双方向读取、UUID 大小写归一化、遗留 Redis 缓存干扰回归、
 * 防越权解除、事件与注销清理。
 */
final class BlockTest extends SafetyTestCase
{
    public function testRegistryRefusesUserCarrierAndUnregisteredTypes(): void
    {
        // 注册阶段就拒绝 USER
        $this->expectException(InvalidArgumentException::class);
        $this->registry->registerResolver('USER', new StubTargetResolver('USER'));
    }

    public function testRegistryHandlerAlsoRefusesUserCarrier(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->registry->registerHandler('USER', $this->canHandler);
    }

    public function testBlockByTargetRejectsUserCarrierWithInvalidParam(): void
    {
        [$alice] = $this->twoUsers();

        $this->assertBusinessError(
            fn () => $this->blocks->blockByTarget($alice, 'USER', UuidV7::generate()),
            ErrorCode::INVALID_PARAM, 400, 'USER 载体必须在入口被拒绝',
        );
    }

    public function testUnregisteredCarrierOrMissingTargetReturnsNotFound(): void
    {
        [$alice] = $this->twoUsers();

        // 没注册解析器的载体：404，与「目标不存在」不区分
        $registry = new TargetRegistry();
        $registry->registerResolver('CAN', $this->canResolver);
        $blocks = new BlockService($registry);
        $this->assertBusinessError(
            fn () => $blocks->blockByTarget($alice, 'CONVERSATION', UuidV7::generate()),
            ErrorCode::NOT_FOUND, 404,
        );

        // 解析器存在但目标不存在：404
        $this->assertBusinessError(
            fn () => $this->blocks->blockByTarget($alice, 'CAN', UuidV7::generate()),
            ErrorCode::NOT_FOUND, 404,
        );
    }

    public function testBlockingSelfThroughContentCarrierIsRejected(): void
    {
        $alice = $this->makeUser()['user']['id'];
        $canId = UuidV7::generate();
        $this->canResolver->add($canId, $alice);

        $this->assertBusinessError(
            fn () => $this->blocks->blockByTarget($alice, 'CAN', $canId),
            ErrorCode::CANNOT_BLOCK_SELF, 400,
        );
        $this->assertSame(0, self::rowCount('user_blocks'));
    }

    public function testBlockByTargetWritesRowWithDesensitizedContextAndEmitsEvent(): void
    {
        [$alice, $bob] = $this->twoUsers();
        $canId = UuidV7::generate();
        $this->canResolver->add($canId, $bob, '一条罐头');
        $this->listen('safety.user_blocked');

        $view = $this->blocks->blockByTarget($alice, 'CAN', $canId);

        $this->assertSame(['id', 'source_type', 'display_label', 'created_at'], array_keys($view));
        $this->assertSame('CAN', $view['source_type']);
        $this->assertSame('一条罐头', $view['display_label']);
        $this->assertStringNotContainsString($bob, json_encode($view), '出站视图不得暴露对方 user_id');

        $row = DB::table('user_blocks')->where('id', $view['id'])->first();
        $this->assertSame($alice, $row->blocker_user_id);
        $this->assertSame($bob, $row->blocked_user_id);
        $context = json_decode((string) $row->source_context, true);
        $this->assertSame(['source_type' => 'CAN', 'display_label' => '一条罐头'], $context);

        $this->assertCount(1, $this->events['safety.user_blocked'] ?? []);
        $this->assertSame(
            ['blocker_user_id' => $alice, 'blocked_user_id' => $bob, 'block_id' => $view['id']],
            $this->events['safety.user_blocked'][0],
        );
    }

    public function testDuplicateBlockViaConflictReturnsAlreadyBlocked(): void
    {
        [$alice, $bob] = $this->twoUsers();
        $canId = UuidV7::generate();
        $this->canResolver->add($canId, $bob);

        $this->blocks->blockByTarget($alice, 'CAN', $canId);
        $this->assertBusinessError(
            fn () => $this->blocks->blockByTarget($alice, 'CAN', $canId),
            ErrorCode::ALREADY_BLOCKED, 409,
        );
        // 同一对用户的另一条载体拉黑同一人同样命中复合主键
        $commentId = UuidV7::generate();
        $this->commentResolver->add($commentId, $bob);
        $this->assertBusinessError(
            fn () => $this->blocks->blockByTarget($alice, 'COMMENT', $commentId),
            ErrorCode::ALREADY_BLOCKED, 409,
        );
        $this->assertSame(1, self::rowCount('user_blocks'));
    }

    public function testMutualBlockingIsBidirectionalAndIsolatedFromThirdParties(): void
    {
        [$alice, $bob, $carol] = [$this->makeUser()['user']['id'], $this->makeUser()['user']['id'], $this->makeUser()['user']['id']];

        $this->blocks->blockUsersInternal($alice, $bob, 'CAN', '测试载体');

        $this->assertTrue($this->blocks->isMutuallyBlocked($alice, $bob));
        $this->assertTrue($this->blocks->isMutuallyBlocked($bob, $alice), '判定是双向的');
        $this->assertFalse($this->blocks->isMutuallyBlocked($alice, $carol));
        $this->assertFalse($this->blocks->isMutuallyBlocked($bob, $carol));

        // 反方向单独拉黑同样生效
        $this->blocks->blockUsersInternal($carol, $alice, 'COMMENT', '测试载体');
        $this->assertTrue($this->blocks->isMutuallyBlocked($alice, $carol));
        $peers = $this->blocks->getMutuallyBlockedUserIds($alice);
        sort($peers);
        $expected = [$bob, $carol];
        sort($expected);
        $this->assertSame($expected, $peers, 'alice 的关联对端是双向并集');
        $this->assertSame([$alice], $this->blocks->getMutuallyBlockedUserIds($carol));

        // 捞罐过滤：carol 的候选里去掉 alice
        $this->assertSame([$bob], $this->blocks->filterAllowedUserIds($carol, [$alice, $bob]));
        $this->assertSame([], $this->blocks->filterAllowedUserIds($alice, [$bob, $carol]));
    }

    /** 拉黑与解除后立即读取：判定、关联对端与候选过滤在两个方向都与数据库一致（无缓存延迟） */
    public function testReadsAfterBlockAndUnblockInBothDirections(): void
    {
        [$alice, $bob] = $this->twoUsers();

        // alice 拉黑 bob：双方向立即读到关系
        $view = $this->blocks->blockUsersInternal($alice, $bob, 'CAN', '测试载体');
        $this->assertTrue($this->blocks->isMutuallyBlocked($alice, $bob));
        $this->assertTrue($this->blocks->isMutuallyBlocked($bob, $alice));
        $this->assertSame([$bob], $this->blocks->getMutuallyBlockedUserIds($alice));
        $this->assertSame([$alice], $this->blocks->getMutuallyBlockedUserIds($bob));
        $this->assertSame([], $this->blocks->filterAllowedUserIds($alice, [$bob]));
        $this->assertSame([], $this->blocks->filterAllowedUserIds($bob, [$alice]));

        // 反方向再拉黑一行（carol→alice 之外的独立关系）：解除按发起者记录逐条生效
        $this->blocks->blockUsersInternal($bob, $alice, 'COMMENT', '测试载体');
        $this->assertSame(2, self::rowCount('user_blocks'));
        $this->assertTrue($this->blocks->isMutuallyBlocked($alice, $bob), '双向各有独立行时关系仍然成立');

        // alice 解除自己发起的那条：另一方向的 bob→alice 行仍在，关系保持
        $this->blocks->unblock($alice, $view['id']);
        $this->assertTrue($this->blocks->isMutuallyBlocked($alice, $bob), '只解除单方向行时关系不消失');
        $this->assertSame([$alice], $this->blocks->getMutuallyBlockedUserIds($bob));

        // bob 也解除后：两个方向的读取全部恢复为空
        $this->blocks->unblock($bob, DB::table('user_blocks')->where('blocker_user_id', $bob)->value('id'));
        $this->assertSame(0, self::rowCount('user_blocks'));
        $this->assertFalse($this->blocks->isMutuallyBlocked($alice, $bob));
        $this->assertFalse($this->blocks->isMutuallyBlocked($bob, $alice));
        $this->assertSame([], $this->blocks->getMutuallyBlockedUserIds($alice));
        $this->assertSame([], $this->blocks->getMutuallyBlockedUserIds($bob));
        $this->assertSame([$bob], $this->blocks->filterAllowedUserIds($alice, [$bob]));
        $this->assertSame([$alice], $this->blocks->filterAllowedUserIds($bob, [$alice]));
    }

    /** 大写形式访问与全小写等价：判定、关联查询与过滤的入参输出全部按小写归一化 */
    public function testUuidCaseIsNormalizedAcrossQueriesAndFilters(): void
    {
        [$alice, $bob, $carol] = $this->threeUsers();
        $this->blocks->blockUsersInternal($alice, $bob, 'CAN', '测试载体');

        // 大写入参的判定、关联查询与过滤，与全小写等价
        $this->assertTrue($this->blocks->isMutuallyBlocked(strtoupper($alice), strtoupper($bob)));
        $this->assertTrue($this->blocks->isMutuallyBlocked(strtoupper($bob), $alice));
        $this->assertFalse($this->blocks->isMutuallyBlocked(strtoupper($alice), strtoupper($carol)));
        $this->assertSame([$bob], $this->blocks->getMutuallyBlockedUserIds(strtoupper($alice)), '关联输出归一化为小写');
        $this->assertSame([strtoupper($carol)], $this->blocks->filterAllowedUserIds(strtoupper($alice), [strtoupper($bob), strtoupper($carol)]), '过滤保留原候选值与顺序');

        // 自比较（含大写）恒为 false
        $this->assertFalse($this->blocks->isMutuallyBlocked($alice, $alice));
        $this->assertFalse($this->blocks->isMutuallyBlocked(strtoupper($bob), strtoupper($bob)));
    }

    /**
     * 遗留 Redis 缓存干扰回归：历史版本的 block:rel:{user_id} 缓存键（含空集哨兵与错误成员）
     * 残留在 Redis 里时，读取仍然完全以 PostgreSQL 为准，互不干扰；写入路径也不再触碰缓存键。
     */
    public function testStaleRedisCacheKeysDoNotInterfereWithReads(): void
    {
        [$alice, $bob, $carol] = $this->threeUsers();
        $redis = IdentityTestApp::redis();

        // 预埋历史遗留缓存：alice 的键声称「空关系（哨兵）+ 误拉黑 carol」，还带大写变体键
        $legacyKey = "block:rel:$alice";
        $redis->command('sAdd', [$legacyKey, '__EMPTY__', $carol]);
        $redis->command('expire', [$legacyKey, 3600]);
        $redis->command('sAdd', ['block:rel:' . strtoupper($alice), $bob]);

        // alice→bob 有真实行：即便遗留缓存写着哨兵（声称无关系）也必须判定为已拉黑
        $this->blocks->blockUsersInternal($alice, $bob, 'CAN', '测试载体');
        $this->assertTrue($this->blocks->isMutuallyBlocked($alice, $bob), '遗留哨兵不得把真实拉黑误判为无关系');
        $this->assertFalse($this->blocks->isMutuallyBlocked($alice, $carol), '遗留成员不得把无关用户误判为已拉黑');
        $this->assertSame([$bob], $this->blocks->getMutuallyBlockedUserIds($alice), '关联只来自 PostgreSQL');
        $this->assertSame([$carol], $this->blocks->filterAllowedUserIds($alice, [$bob, $carol]));

        // 遗留键原样保留（读写路径不再触碰它），不会因为读取被重建或误删
        $this->assertContains('__EMPTY__', $redis->command('sMembers', [$legacyKey]));

        // 解除后读取立即恢复：遗留缓存内容不产生反向干扰
        $this->blocks->unblock($alice, DB::table('user_blocks')->where('blocker_user_id', $alice)->value('id'));
        $this->assertFalse($this->blocks->isMutuallyBlocked($alice, $bob));
        $this->assertSame([], $this->blocks->getMutuallyBlockedUserIds($alice));
        $this->assertSame([$bob, $carol], $this->blocks->filterAllowedUserIds($alice, [$bob, $carol]), '无拉黑时过滤原样保留全部候选');

        // 清理本用例预埋的遗留键，不影响同库其他用例
        $this->flushRedisKeys([$legacyKey, 'block:rel:' . strtoupper($alice)]);
    }

    /** 游标解码的形状与时间校验：JSON 标量、相对时间、非法日期一律 400，绝不 500 */
    public function testMalformedCursorsReturn400InsteadOfCrashing(): void
    {
        $alice = $this->makeUser()['user']['id'];
        $this->blocks->blockUsersInternal($alice, UuidV7::generate(), 'CAN', '测试载体');
        // 两条数据才有「下一页」游标可验证
        $this->blocks->blockUsersInternal($alice, UuidV7::generate(), 'COMMENT', '测试载体2');

        $payloads = [
            // JSON 标量：合法 JSON 但不是对象，旧实现会 TypeError（500）
            'scalar string' => base64_encode('"hello"'),
            'scalar number' => base64_encode('123'),
            'scalar null' => base64_encode('null'),
            'scalar bool' => base64_encode('true'),
            // strtotime 会放行的相对时间 / 宽松格式，传给 PG 会 500
            'relative now' => base64_encode(json_encode(['t' => 'now', 'id' => UuidV7::generate()])),
            'relative day' => base64_encode(json_encode(['t' => '+1 day', 'id' => UuidV7::generate()])),
            'date only' => base64_encode(json_encode(['t' => '2026-12-02', 'id' => UuidV7::generate()])),
            'impossible date' => base64_encode(json_encode(['t' => '2026-13-99T99:99:99Z', 'id' => UuidV7::generate()])),
            'fake calendar date' => base64_encode(json_encode(['t' => '2026-02-31T00:00:00Z', 'id' => UuidV7::generate()])),
            // PHP 接受 ±23:59 偏移而 PG 拒绝：超过 ±14:00 的 ISO 偏移必须 400
            'offset beyond 14h' => base64_encode(json_encode(['t' => '2026-12-02T00:00:00+16:00', 'id' => UuidV7::generate()])),
            'no offset' => base64_encode(json_encode(['t' => '2026-12-02T00:00:00', 'id' => UuidV7::generate()])),
            'bad id' => base64_encode(json_encode(['t' => '2026-12-02T00:00:00Z', 'id' => 'not-a-uuid'])),
            'missing fields' => base64_encode(json_encode(['t' => '2026-12-02T00:00:00Z'])),
        ];
        foreach ($payloads as $label => $cursor) {
            $this->assertBusinessError(
                fn () => $this->blocks->listForUser($alice, 20, $cursor),
                ErrorCode::INVALID_PARAM, 400, $label,
            );
        }

        // 合法形状（Z 与 +08:00 偏移、带 / 不带微秒）不被误伤；/blocks 维持既有无域绑定游标合约
        $valid = base64_encode(json_encode(['t' => '2026-12-02T00:00:00.000000Z', 'id' => UuidV7::generate()]));
        $this->assertSame(['items' => [], 'next_cursor' => null], $this->blocks->listForUser($alice, 20, $valid));
        $validOffset = base64_encode(json_encode(['t' => '2026-12-02T08:00:00+08:00', 'id' => UuidV7::generate()]));
        $this->assertSame(['items' => [], 'next_cursor' => null], $this->blocks->listForUser($alice, 20, $validOffset));

        // 真实翻页游标（带微秒）仍然工作：第 1 页取 1 条后，剩余 1 条可经游标取出
        $page = $this->blocks->listForUser($alice, 1);
        $this->assertIsString($page['next_cursor']);
        $rest = $this->blocks->listForUser($alice, 20, $page['next_cursor']);
        $this->assertCount(1, $rest['items']);
        $this->assertNull($rest['next_cursor'], '翻完即无下一页游标');
    }

    public function testUnblockRequiresOwnerValidatesUuidAndReadsRevertImmediately(): void
    {
        [$alice, $bob] = $this->twoUsers();
        $view = $this->blocks->blockUsersInternal($alice, $bob, 'CAN', '测试载体');
        $this->listen('safety.user_unblocked');

        // 非法 UUID / 他人 / 不存在 → 一律 404
        $this->assertBusinessError(fn () => $this->blocks->unblock($alice, 'not-a-uuid'), ErrorCode::NOT_FOUND, 404);
        $this->assertBusinessError(fn () => $this->blocks->unblock($bob, $view['id']), ErrorCode::NOT_FOUND, 404, '被拉黑方不能解除别人的拉黑');
        $this->assertBusinessError(fn () => $this->blocks->unblock($alice, UuidV7::generate()), ErrorCode::NOT_FOUND, 404);

        $this->blocks->unblock($alice, $view['id']);

        $this->assertSame(0, self::rowCount('user_blocks'));
        $this->assertFalse($this->blocks->isMutuallyBlocked($alice, $bob));
        $this->assertSame([], $this->blocks->getMutuallyBlockedUserIds($alice));
        $this->assertSame([], $this->blocks->getMutuallyBlockedUserIds($bob), '解除后双方向读取立即恢复');
        $this->assertCount(1, $this->events['safety.user_unblocked'] ?? []);
        $this->assertSame(
            ['blocker_user_id' => $alice, 'blocked_user_id' => $bob, 'block_id' => $view['id']],
            $this->events['safety.user_unblocked'][0],
        );

        // 幂等失败：再次解除 404，且不再发事件
        $this->assertBusinessError(fn () => $this->blocks->unblock($alice, $view['id']), ErrorCode::NOT_FOUND, 404);
        $this->assertCount(1, $this->events['safety.user_unblocked']);
    }

    public function testListPaginatesByKeysetCursorAndClampsLimit(): void
    {
        $alice = $this->makeUser()['user']['id'];
        // 拉黑表不校验对端账号存在（无跨模块外键），分页测试直接用生成 UUID 提速
        for ($i = 0; $i < 25; $i++) {
            $this->blocks->blockUsersInternal($alice, UuidV7::generate(), 'CAN', "载体$i");
        }

        $first = $this->blocks->listForUser($alice);
        $this->assertCount(20, $first['items']);
        $this->assertIsString($first['next_cursor']);
        foreach ($first['items'] as $item) {
            $this->assertSame(['id', 'source_type', 'display_label', 'created_at'], array_keys($item));
        }

        $second = $this->blocks->listForUser($alice, 20, $first['next_cursor']);
        $this->assertCount(5, $second['items']);
        $this->assertNull($second['next_cursor'], '分页耗尽后无下一页游标');

        // 无重叠
        $this->assertSame([], array_intersect(array_column($first['items'], 'id'), array_column($second['items'], 'id')));

        // limit 上限 50、下限 1
        for ($i = 25; $i < 55; $i++) {
            $this->blocks->blockUsersInternal($alice, UuidV7::generate(), 'COMMENT', "载体$i");
        }
        $this->assertCount(50, $this->blocks->listForUser($alice, 100)['items']);
        $this->assertCount(1, $this->blocks->listForUser($alice, 0)['items']);

        // 非法游标 400
        $this->assertBusinessError(fn () => $this->blocks->listForUser($alice, 20, 'broken-cursor'), ErrorCode::INVALID_PARAM, 400);
        $this->assertBusinessError(fn () => $this->blocks->listForUser($alice, 20, base64_encode('{"t":"nope","id":"x"}')), ErrorCode::INVALID_PARAM, 400);
    }

    public function testCleanupForDeletedUserRemovesBothDirections(): void
    {
        [$alice, $bob, $carol] = $this->threeUsers();
        $this->blocks->blockUsersInternal($alice, $bob, 'CAN', '测试载体');
        $this->blocks->blockUsersInternal($carol, $alice, 'COMMENT', '测试载体');
        $this->blocks->blockUsersInternal($bob, $carol, 'CONVERSATION', '测试载体');

        $deleted = $this->blocks->cleanupForDeletedUser($alice);

        $this->assertSame(2, $deleted, 'alice 参与的两条关系（发起与被拉黑）都被删除');
        $this->assertSame(1, self::rowCount('user_blocks'), 'bob→carol 的关系不受影响');
        // 清理后读取：bob / carol 的关联不再包含 alice，仍保留彼此的关系
        $bobPeers = $this->blocks->getMutuallyBlockedUserIds($bob);
        $carolPeers = $this->blocks->getMutuallyBlockedUserIds($carol);
        $this->assertNotContains($alice, $bobPeers);
        $this->assertContains($carol, $bobPeers);
        $this->assertNotContains($alice, $carolPeers);
        $this->assertContains($bob, $carolPeers);
        $this->assertTrue($this->blocks->isMutuallyBlocked($bob, $carol));
        $this->assertFalse($this->blocks->isMutuallyBlocked($alice, $bob));
    }

    public function testIdentityUserDeletedEventTriggersCleanupThroughRealListener(): void
    {
        [$alice, $bob] = $this->twoUsers();
        $this->blocks->blockUsersInternal($alice, $bob, 'CAN', '测试载体');

        // 走真实注销路径：AccountService 在事务提交后发布 identity.user_deleted，
        // config/event.php 注册的生产监听器清理双向拉黑
        $credential = 'deleter-' . bin2hex(random_bytes(6));
        $session = $this->registerVia('wechat', $credential);
        $deleterId = $session['user']['id'];
        $sid = $this->sidOf($session);
        // 注销必须使用 action=delete 的重验票据（bind 票据不能用于注销）
        $ticket = $this->reauthTicket($session, 'wechat', $credential, TicketStore::ACTION_DELETE);
        $this->blocks->blockUsersInternal($deleterId, $bob, 'CAN', '测试载体');
        $this->blocks->blockUsersInternal($bob, $deleterId, 'COMMENT', '测试载体');
        $this->assertSame(3, self::rowCount('user_blocks'));

        $this->account->delete($deleterId, $sid, $ticket);

        $this->assertSame(1, self::rowCount('user_blocks'), '注销提交后监听器清理了该用户的全部拉黑关系');
        // bob 的关联读取：注销用户从关联里消失，与 alice 的既有关系不受影响
        $bobPeers = $this->blocks->getMutuallyBlockedUserIds($bob);
        $this->assertNotContains($deleterId, $bobPeers);
        $this->assertContains($alice, $bobPeers);
        $this->assertTrue(DB::table('users')->where('id', $deleterId)->doesntExist());
    }

    /** @return array{0: string, 1: string} */
    private function twoUsers(): array
    {
        return [$this->makeUser()['user']['id'], $this->makeUser()['user']['id']];
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function threeUsers(): array
    {
        return [$this->makeUser()['user']['id'], $this->makeUser()['user']['id'], $this->makeUser()['user']['id']];
    }
}
