<?php

declare(strict_types=1);

namespace tests\Feature\Safety;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Identity\Service\TicketStore;
use app\Modules\Safety\Service\BlockService;
use app\Modules\Safety\Service\TargetRegistry;
use app\Modules\Safety\Service\BlockCache;
use app\support\UuidV7;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use tests\Support\IdentityTestApp;
use tests\Support\StubTargetResolver;

/**
 * 穿透马甲拉黑：载体白名单、解析失败、自拉黑、重复拉黑、双向判定、
 * Redis 缓存与空集哨兵、双端失效、防越权解除、事件与注销清理。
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
        $blocks = new BlockService($registry, $this->cache);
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

    public function testEmptySetSentinelPreventsCachePenetration(): void
    {
        $alice = $this->makeUser()['user']['id'];
        $key = "block:rel:$alice";
        $this->flushRedisKeys([$key]);

        $this->assertSame([], $this->blocks->getMutuallyBlockedUserIds($alice));
        // 空关系也建缓存，写入哨兵成员
        $this->assertSame(1, (int) IdentityTestApp::redis()->command('exists', [$key]));
        $this->assertContains(BlockCache::EMPTY_SENTINEL, IdentityTestApp::redis()->command('sMembers', [$key]));
        // 读取过滤哨兵
        $this->assertSame([], $this->cache->getBlockedIds($alice));

        $ttl = (int) IdentityTestApp::redis()->command('ttl', [$key]);
        $this->assertGreaterThan(0, $ttl);
        $this->assertLessThanOrEqual((int) config('safety.block_cache_ttl'), $ttl);
    }

    /** 大写形式访问不得分裂缓存键或绕过判定：键、集合成员与判定全部按小写归一化 */
    public function testUuidCaseIsNormalizedAcrossCacheKeysQueriesAndFilters(): void
    {
        // 清掉同库其他用例残留的缓存键，保证「全小写键」断言只看到本用例写入的键
        $stale = IdentityTestApp::redis()->command('keys', ['block:rel:*']);
        $this->flushRedisKeys(is_array($stale) ? $stale : []);

        [$alice, $bob, $carol] = $this->threeUsers();
        $this->blocks->blockUsersInternal($alice, $bob, 'CAN', '测试载体');

        // 大写入参的判定、关联查询与过滤，与全小写等价
        $this->assertTrue($this->blocks->isMutuallyBlocked(strtoupper($alice), strtoupper($bob)));
        $this->assertTrue($this->blocks->isMutuallyBlocked(strtoupper($bob), $alice));
        $this->assertFalse($this->blocks->isMutuallyBlocked(strtoupper($alice), strtoupper($carol)));
        $this->assertSame([$bob], $this->cache->getBlockedIds(strtoupper($alice)));
        $this->assertSame([strtoupper($carol)], $this->blocks->filterAllowedUserIds(strtoupper($alice), [strtoupper($bob), strtoupper($carol)]), '过滤保留原候选值与顺序');

        // 自比较（含大写）恒为 false
        $this->assertFalse($this->blocks->isMutuallyBlocked($alice, $alice));
        $this->assertFalse($this->blocks->isMutuallyBlocked(strtoupper($bob), strtoupper($bob)));

        // Redis 中只存在小写键：大写访问命中同一键，没有大小写分裂
        $keys = IdentityTestApp::redis()->command('keys', ['block:rel:*']);
        $this->assertNotEmpty($keys);
        foreach ($keys as $key) {
            $this->assertSame(strtolower($key), $key, "缓存键必须全小写：$key");
        }
        $this->assertContains($bob, IdentityTestApp::redis()->command('sMembers', ["block:rel:$alice"]));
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

        // 合法形状（Z 与 +00:00 偏移、带 / 不带微秒）不被误伤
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

    public function testCacheIsInvalidatedOnBothSidesAfterBlock(): void
    {
        [$alice, $bob] = $this->twoUsers();
        // 预热双端缓存（空哨兵）
        $this->blocks->getMutuallyBlockedUserIds($alice);
        $this->blocks->getMutuallyBlockedUserIds($bob);
        $redis = IdentityTestApp::redis();
        $this->assertContains(BlockCache::EMPTY_SENTINEL, $redis->command('sMembers', ["block:rel:$alice"]));
        $this->assertContains(BlockCache::EMPTY_SENTINEL, $redis->command('sMembers', ["block:rel:$bob"]));

        $this->blocks->blockUsersInternal($alice, $bob, 'CAN', '测试载体');

        // 双端键已失效重建：各自读到对端
        $this->assertSame([$bob], $this->cache->getBlockedIds($alice));
        $this->assertSame([$alice], $this->cache->getBlockedIds($bob));
        $this->assertNotContains(BlockCache::EMPTY_SENTINEL, $redis->command('sMembers', ["block:rel:$alice"]));
    }

    public function testUnblockRequiresOwnerValidatesUuidAndInvalidatesBothCaches(): void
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
        $this->assertSame([], $this->cache->getBlockedIds($alice));
        $this->assertSame([], $this->cache->getBlockedIds($bob), '解除后双端缓存都已失效');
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

    public function testCleanupForDeletedUserRemovesBothDirectionsAndInvalidatesPeers(): void
    {
        [$alice, $bob, $carol] = $this->threeUsers();
        $this->blocks->blockUsersInternal($alice, $bob, 'CAN', '测试载体');
        $this->blocks->blockUsersInternal($carol, $alice, 'COMMENT', '测试载体');
        $this->blocks->blockUsersInternal($bob, $carol, 'CONVERSATION', '测试载体');

        // 预热缓存，验证清理后对端缓存被失效重建
        foreach ([$alice, $bob, $carol] as $userId) {
            $this->cache->getBlockedIds($userId);
        }

        $deleted = $this->blocks->cleanupForDeletedUser($alice);

        $this->assertSame(2, $deleted, 'alice 参与的两条关系（发起与被拉黑）都被删除');
        $this->assertSame(1, self::rowCount('user_blocks'), 'bob→carol 的关系不受影响');
        // bob / carol 的缓存失效重建后不再包含 alice，仍保留彼此的关系
        $bobPeers = $this->cache->getBlockedIds($bob);
        $carolPeers = $this->cache->getBlockedIds($carol);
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
        // bob 的缓存失效重建：注销用户从关联里消失，与 alice 的既有关系不受影响
        $bobPeers = $this->cache->getBlockedIds($bob);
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
