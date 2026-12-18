<?php

declare(strict_types=1);

namespace tests\Feature\Identity;

use app\exception\ErrorCode;
use app\Modules\Identity\Model\BannedIdentityMarker;
use app\Modules\Identity\Model\Persona;
use app\Modules\Identity\Service\TicketStore;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class IdentityFacadeTest extends IdentityTestCase
{
    public function testAuthorAllowedRequiresAnActiveOwnedPersonaInPersonaMode(): void
    {
        $userId = $this->registerVia()['user']['id'];
        $otherId = $this->registerVia('wechat', 'bob')['user']['id'];
        $personaId = $this->personas->create($userId, '无名氏', null, null)['id'];

        $this->facade->assertAuthorAllowed($userId, 'REAL', null);
        $this->facade->assertAuthorAllowed($userId, 'PERSONA', $personaId);
        $this->assertBusinessError(
            fn () => $this->facade->assertAuthorAllowed($otherId, 'PERSONA', $personaId),
            ErrorCode::PERSONA_NOT_FOUND, 404,
        );
        $this->assertBusinessError(
            fn () => $this->facade->assertAuthorAllowed($userId, 'PERSONA', null),
            ErrorCode::PERSONA_NOT_FOUND, 404,
        );
        $this->assertBusinessError(
            fn () => $this->facade->assertAuthorAllowed($userId, 'UNKNOWN', null),
            ErrorCode::INVALID_PARAM, 400,
        );

        $this->personas->delete($userId, $personaId);
        $this->assertBusinessError(
            fn () => $this->facade->assertAuthorAllowed($userId, 'PERSONA', $personaId),
            ErrorCode::PERSONA_NOT_FOUND, 404,
        );
    }

    /** 旧公开契约兼容：assertAuthorAllowed 不拒绝禁言用户；禁言只拦截写路径口径（ForWrite / assertCanSpeak） */
    public function testMuteContractIsWritePathOnly(): void
    {
        $userId = $this->registerVia()['user']['id'];
        $personaId = $this->personas->create($userId, '无名氏', null, null)['id'];
        DB::table('users')->where('id', $userId)->update(['status' => 2]);

        // 旧契约：禁言用户仍通过 assertAuthorAllowed（存在 + 未封禁 + 分身归属）
        $this->facade->assertAuthorAllowed($userId, 'REAL', null);
        $this->facade->assertAuthorAllowed($userId, 'PERSONA', $personaId);

        // 写路径口径：禁言被拒（FORBIDDEN 账号已被禁言）
        $this->assertBusinessError(
            fn () => $this->facade->assertCanSpeak($userId),
            ErrorCode::FORBIDDEN, 403,
        );
        $this->assertBusinessError(
            fn () => $this->facade->assertAuthorAllowedForWrite($userId, 'REAL', null),
            ErrorCode::FORBIDDEN, 403,
        );

        // 解除禁言后写路径恢复
        DB::table('users')->where('id', $userId)->update(['status' => 1]);
        $this->facade->assertCanSpeak($userId);
        $this->facade->assertAuthorAllowedForWrite($userId, 'PERSONA', $personaId);
    }

    public function testBatchPreservesKeysAndQueriesEachRequestedTableOnce(): void
    {
        $userId = $this->registerVia()['user']['id'];
        $otherId = $this->registerVia('wechat', 'bob')['user']['id'];
        DB::table('users')->where('id', $userId)->update(['nickname' => '公开真身', 'is_guardian' => true]);
        $personaId = $this->personas->create($userId, '无名氏', 'cat', 'calm')['id'];
        $otherPersonaId = $this->personas->create($otherId, '访客', null, null)['id'];

        $op = ['mode' => 'REAL', 'user_id' => strtoupper($userId), 'show_guardian' => true];
        $reply = ['mode' => 'REAL', 'user_id' => $userId];
        $other = ['mode' => 'REAL', 'user_id' => $otherId];
        $person = ['mode' => 'PERSONA', 'persona_id' => strtoupper($personaId), 'scoped_token' => '1234567890abcdef', 'is_op' => true];
        $otherPerson = ['mode' => 'PERSONA', 'persona_id' => $otherPersonaId, 'scoped_token' => 'abcdef1234567890'];

        $realView = ['mode' => 'REAL', 'user_id' => $userId, 'display_name' => '公开真身', 'avatar_url' => null];
        $otherView = [
            'mode' => 'REAL', 'user_id' => $otherId, 'display_name' => '雾港用户', 'avatar_url' => null, 'is_guardian' => false,
        ];
        $personaView = [
            'mode' => 'PERSONA', 'scoped_token' => '1234567890abcdef', 'display_name' => '无名氏',
            'avatar_code' => 'cat', 'mood_tag' => 'calm', 'is_op' => true,
        ];
        $otherPersonaView = [
            'mode' => 'PERSONA', 'scoped_token' => 'abcdef1234567890', 'display_name' => '访客',
            'avatar_code' => null, 'mood_tag' => null, 'is_op' => false,
        ];

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->assertSame([], $this->facade->renderAuthorsBatch([]));
            $this->assertSame([], DB::getQueryLog());

            $this->assertSame(
                [9 => $personaView, 'guest' => $otherPersonaView],
                $this->facade->renderAuthorsBatch([9 => $person, 'guest' => $otherPerson]),
            );
            $personaQueries = DB::getQueryLog();
            $this->assertCount(1, $personaQueries);
            /** @noinspection SqlNoDataSourceInspection PostgreSQL 由 docker compose 提供，IDE 侧不配置数据源。 */
            $this->assertStringContainsString('select "id", "alias_name", "avatar_code", "mood_tag" from "personas"', $personaQueries[0]['query']);
            $this->assertStringNotContainsString('is_deleted', $personaQueries[0]['query']);

            DB::flushQueryLog();
            $this->assertSame(
                ['op' => $realView + ['is_guardian' => true], 2 => $otherView],
                $this->facade->renderAuthorsBatch(['op' => $op, 2 => $other]),
            );
            $userQueries = DB::getQueryLog();
            $this->assertCount(1, $userQueries);
            /** @noinspection SqlNoDataSourceInspection PostgreSQL 由 docker compose 提供，IDE 侧不配置数据源。 */
            $this->assertStringContainsString('select "id", "nickname", "avatar_media_id", "is_guardian" from "users"', $userQueries[0]['query']);

            DB::flushQueryLog();
            $this->assertSame([
                'op' => $realView + ['is_guardian' => true],
                9 => $personaView,
                'reply' => $realView + ['is_guardian' => false],
                2 => $otherView,
                'guest' => $otherPersonaView,
            ], $this->facade->renderAuthorsBatch(['op' => $op, 9 => $person, 'reply' => $reply, 2 => $other, 'guest' => $otherPerson]));
            $this->assertSame(
                [$userQueries[0]['query'], $personaQueries[0]['query']],
                array_column(DB::getQueryLog(), 'query'),
            );
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function testBatchRendersCurrentPersonaProfileThroughUpdateAndSoftDeletion(): void
    {
        $userId = $this->registerVia()['user']['id'];
        $personaId = $this->personas->create($userId, '无名氏', 'cat', 'calm')['id'];
        $spec = ['mode' => 'PERSONA', 'persona_id' => $personaId, 'scoped_token' => '1234567890abcdef'];
        $expected = [
            'mode' => 'PERSONA', 'scoped_token' => '1234567890abcdef', 'display_name' => '无名氏',
            'avatar_code' => 'cat', 'mood_tag' => 'calm', 'is_op' => false,
        ];
        $this->assertSame([$expected], $this->facade->renderAuthorsBatch([$spec]));

        $this->personas->update($userId, $personaId, ['alias_name' => '新昵称', 'avatar_code' => 'fox']);
        $expected['display_name'] = '新昵称';
        $expected['avatar_code'] = 'fox';
        $this->assertSame([$expected], $this->facade->renderAuthorsBatch([$spec]));

        $this->personas->delete($userId, $personaId);
        $this->assertSame([$expected], $this->facade->renderAuthorsBatch([$spec]));
    }

    public function testBatchFallsBackForMissingOrInvalidPersonaIdsAndInvalidUserIds(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $personaId = $this->personas->create($userId, '即将注销', 'cat', 'calm')['id'];
        $reauth = $this->reauthTicket($session, 'wechat', 'alice', TicketStore::ACTION_DELETE);
        $this->account->delete($userId, $this->sidOf($session), $reauth);
        $this->expireDeletionPeriod();
        $this->assertFalse(Persona::query()->whereKey($personaId)->exists());

        $spec = ['mode' => 'PERSONA', 'scoped_token' => '1234567890abcdef', 'is_op' => true];
        $fallback = [
            'mode' => 'PERSONA', 'scoped_token' => '1234567890abcdef', 'display_name' => '已注销用户',
            'avatar_code' => null, 'mood_tag' => null, 'is_op' => true,
        ];
        $this->assertSame([
            'deleted' => $fallback,
            'missing' => $fallback,
            'invalid' => $fallback,
            'invalid_real' => [
                'mode' => 'REAL', 'user_id' => null, 'display_name' => '已注销用户', 'avatar_url' => null, 'is_guardian' => false,
            ],
        ], $this->facade->renderAuthorsBatch([
            'deleted' => $spec + ['persona_id' => $personaId],
            'missing' => $spec + ['persona_id' => UuidV7::generate()],
            'invalid' => $spec + ['persona_id' => 'urn:uuid:' . $personaId],
            'invalid_real' => ['mode' => 'REAL', 'user_id' => 'bad-uuid'],
        ]));
    }

    public function testBatchKeepsDeletedRealAuthorsWithoutExposingTheirIdentity(): void
    {
        $session = $this->registerVia();
        $deletedId = $session['user']['id'];
        $activeId = $this->registerVia('wechat', 'bob')['user']['id'];
        $reauth = $this->reauthTicket($session, 'wechat', 'alice', TicketStore::ACTION_DELETE);
        $this->account->delete($deletedId, $this->sidOf($session), $reauth);
        $this->expireDeletionPeriod();

        $this->assertSame([
            'deleted' => [
                'mode' => 'REAL', 'user_id' => null, 'display_name' => '已注销用户', 'avatar_url' => null, 'is_guardian' => false,
            ],
            'active' => [
                'mode' => 'REAL', 'user_id' => $activeId, 'display_name' => '雾港用户', 'avatar_url' => null, 'is_guardian' => false,
            ],
        ], $this->facade->renderAuthorsBatch([
            'deleted' => ['mode' => 'REAL', 'user_id' => $deletedId, 'show_guardian' => true],
            'active' => ['mode' => 'REAL', 'user_id' => $activeId],
        ]));
    }

    public function testBothAuthorModesRequireAnExistingUnbannedUser(): void
    {
        $userId = $this->registerVia()['user']['id'];
        $personaId = $this->personas->create($userId, '我的分身', null, null)['id'];
        $missingId = UuidV7::generate();
        $this->facade->banUser($userId, 'moderation');

        foreach (['REAL' => null, 'PERSONA' => $personaId] as $mode => $id) {
            $this->assertBusinessError(
                fn () => $this->facade->assertAuthorAllowed($missingId, $mode, $id),
                ErrorCode::NOT_FOUND, 404,
            );
            $this->assertBusinessError(
                fn () => $this->facade->assertAuthorAllowed($userId, $mode, $id),
                ErrorCode::ACCOUNT_BANNED, 403,
            );
        }
    }

    public function testBanRevokesAllSessionsAndKeepsLongestExpiryUntilLifted(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $second = $this->loginVia();
        $expires = CarbonImmutable::now()->addDays(2);
        $this->facade->banUser($userId, 'ban', $expires);
        $this->assertSame(0, DB::table('user_refresh_tokens')->whereNull('revoked_at')->count());
        foreach ([$session, $second] as $entry) {
            $this->assertBusinessError(fn () => $this->tokens->authenticate($entry['access_token']), ErrorCode::TOKEN_REVOKED, 401);
        }
        $this->assertFalse($this->facade->isUserActive($userId));
        $this->assertBusinessError(fn () => $this->facade->assertCanSpeak($userId), ErrorCode::ACCOUNT_BANNED, 403);

        $marker = BannedIdentityMarker::query()->sole();
        $this->facade->banUser($userId, 'shorter', $expires->subDay());
        $this->assertTrue($marker->refresh()->expires_at->equalTo($expires));
        $this->facade->banUser($userId, 'longer', $expires->addDay());
        $this->assertTrue($marker->refresh()->expires_at->equalTo($expires->addDay()));
        $this->facade->banUser($userId, 'permanent');
        $this->facade->banUser($userId, 'timed', $expires);
        $this->assertNull($marker->refresh()->expires_at);
        $this->assertSame(1, self::rowCount('banned_identity_markers'));

        $this->facade->muteUser($userId);
        $this->facade->unmuteUser($userId);
        $this->assertFalse($this->facade->isUserActive($userId), '禁言操作不能解封账号');

        $this->facade->unbanUser($userId);
        $this->facade->assertCanSpeak($userId);
        $this->assertTrue($this->facade->isUserActive($userId));
        $this->assertNotNull($marker->refresh()->lifted_at);
        $this->assertBusinessError(fn () => $this->tokens->authenticate($session['access_token']), ErrorCode::TOKEN_REVOKED, 401);
        $this->assertSame($userId, $this->loginVia()['user']['id']);

        $this->facade->banUser($userId, 'another ban');
        $this->assertSame(2, self::rowCount('banned_identity_markers'), '重新封禁保留已解封的标记历史');
        $current = BannedIdentityMarker::query()->whereNull('lifted_at')->sole();
        $this->bannedIdentities->liftMarker($current->id);
        $this->assertNotNull($current->refresh()->lifted_at);
        $this->assertFalse($this->facade->isUserActive($userId), '单标记解封不会修改账号状态');
    }

    public function testBanRollsBackAccountAndSessionsIfMarkerWriteFails(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        try {
            $this->facade->banUser($userId, str_repeat('x', 256));
            $this->fail('预期标记写入失败');
        } catch (QueryException $e) {
            $this->assertSame('22001', $e->getCode());
        }

        $this->assertTrue($this->facade->isUserActive($userId));
        $this->assertSame($userId, $this->tokens->authenticate($session['access_token'])[0]);
        $this->assertSame(0, self::rowCount('banned_identity_markers'));
    }

    public function testMuteKeepsSessionActiveAndFacadeReturnsTrustAndPushDevices(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $missing = UuidV7::generate();
        $this->assertFalse($this->facade->isUserActive($missing));
        $this->assertBusinessError(fn () => $this->facade->getTrustScore($missing), ErrorCode::NOT_FOUND, 404);
        $this->assertSame(10, $this->facade->getTrustScore($userId));
        $this->assertSame([], $this->facade->getPushDevices($userId));

        $this->facade->muteUser($userId);
        $this->assertTrue($this->facade->isUserActive($userId));
        $this->assertSame($userId, $this->tokens->authenticate($session['access_token'])[0]);
        $this->assertBusinessError(fn () => $this->facade->assertCanSpeak($userId), ErrorCode::FORBIDDEN, 403);
        $this->facade->unbanUser($userId);
        $this->assertBusinessError(fn () => $this->facade->assertCanSpeak($userId), ErrorCode::FORBIDDEN, 403);
        $this->facade->unmuteUser($userId);
        $this->facade->assertCanSpeak($userId);

        $this->devices->upsert($userId, $this->sidOf($session), 'ios', 'apns', 'internal-token', 'device');
        $this->assertSame([[
            'platform' => 'ios', 'vendor' => 'apns', 'push_token' => 'internal-token', 'device_id' => 'device',
        ]], $this->facade->getPushDevices($userId));
    }
}
