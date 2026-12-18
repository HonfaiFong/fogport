<?php

namespace tests\Feature\Identity;

use JsonException;
use app\exception\ErrorCode;
use app\Modules\Identity\Model\BannedIdentityMarker;
use app\Modules\Identity\Service\TicketStore;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 被封禁账号的独立注销入口：凭已绑定平台身份发起并确认注销，全程不签发会话。
 */
final class BannedDeletionTest extends IdentityTestCase
{
    /** @throws JsonException */
    public function testDeletionRequestIsOnlyForBannedAccounts(): void
    {
        $this->registerVia();

        $challenge = $this->auth->createChallenge('wechat', TicketStore::PURPOSE_DELETE, null, null)['challenge'];
        $this->assertBusinessError(
            fn () => $this->auth->requestDeletion('wechat', $challenge, 'alice'),
            ErrorCode::FORBIDDEN, 403, '未封禁账号应走登录后的 DELETE /me',
        );

        $challenge = $this->auth->createChallenge('wechat', TicketStore::PURPOSE_DELETE, null, null)['challenge'];
        $this->assertBusinessError(
            fn () => $this->auth->requestDeletion('wechat', $challenge, 'nobody'),
            ErrorCode::FORBIDDEN, 403, '未注册的身份没有账号可注销',
        );
    }

    public static function statesWithoutAnActiveMarker(): array
    {
        return ['无标记' => [false], '原标记已过期' => [true]];
    }

    /** @throws JsonException */
    #[DataProvider('statesWithoutAnActiveMarker')]
    public function testBannedAccountCanRequestAndConfirmDeletionWithoutGettingASession(bool $withExpiredMarker): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        if ($withExpiredMarker) {
            $this->facade->banUser($userId, 'expired', CarbonImmutable::now()->subDay());
        } else {
            $this->ban($userId);
        }

        $this->assertBusinessError(fn () => $this->loginVia(), ErrorCode::ACCOUNT_BANNED, 403, '封禁仍然阻止登录');

        $request = function (): array {
            $challenge = $this->auth->createChallenge('wechat', TicketStore::PURPOSE_DELETE, null, null)['challenge'];

            return $this->auth->requestDeletion('wechat', $challenge, 'alice');
        };
        $result = $request();
        $this->assertSame(['deletion_ticket', 'expires_in'], array_keys($result), '只发注销票据，不含任何 Token');
        $this->assertSame(1, self::rowCount('user_refresh_tokens'), '注销申请不签发新会话');

        // 确认注销后账号数据全部清除，票据不能重放
        $this->account->confirmDeletion($result['deletion_ticket']);
        $this->expireDeletionPeriod();
        $this->assertSame(0, self::rowCount('users'));
        $this->assertSame(0, self::rowCount('user_social_identities'));
        $this->assertSame(0, self::rowCount('user_refresh_tokens'));
        $marker = BannedIdentityMarker::query()->sole();
        $this->assertSame($userId, $marker->source_user_id);
        $this->assertSame('banned_account_deleted', $marker->reason);
        $this->assertNull($marker->expires_at);
        $this->assertBusinessError(fn () => $this->loginVia(), ErrorCode::ACCOUNT_BANNED, 403);
        $this->assertBusinessError(fn () => $this->account->confirmDeletion($result['deletion_ticket']), ErrorCode::SOCIAL_TICKET_INVALID, 400);
    }

    public function testTimedBanSurvivesWechatDeletionUntilExpiryOrAppeal(): void
    {
        $staleTickets = [
            'wechat' => $this->loginVia()['registration_ticket'],
            'qq' => $this->loginVia('qq', 'alice-qq')['registration_ticket'],
        ];
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $sid = $this->sidOf($session);
        $challenge = $this->auth->createChallenge('qq', TicketStore::PURPOSE_BIND, $userId, $sid)['challenge'];
        $this->account->bind($userId, $sid, 'qq', $this->reauthTicket($session), $challenge, 'alice-qq');

        $expiresAt = CarbonImmutable::now()->addDay();
        $this->facade->banUser($userId, 'moderation', $expiresAt);
        $challenge = $this->auth->createChallenge('wechat', TicketStore::PURPOSE_DELETE, null, null)['challenge'];
        $result = $this->auth->requestDeletion('wechat', $challenge, 'alice');
        $this->account->confirmDeletion($result['deletion_ticket']);
        $this->expireDeletionPeriod();

        $this->assertSame(0, self::rowCount('users'));
        $this->assertSame(0, self::rowCount('user_social_identities'));
        $markers = BannedIdentityMarker::query()->orderBy('identity_type')->get();
        $this->assertSame(['qq', 'wechat'], $markers->pluck('identity_type')->all());
        foreach (['qq' => 'alice-qq', 'wechat' => 'alice'] as $provider => $credential) {
            $marker = $markers->firstWhere('identity_type', $provider);
            $this->assertSame($userId, $marker->source_user_id);
            $this->assertSame('moderation', $marker->reason);
            $this->assertNotNull($marker->expires_at);
            $this->assertTrue($marker->expires_at->equalTo($expiresAt));
            $this->assertSame($this->bannedIdentities->hashSocial($provider, "stub-app-$provider", "o-$credential"), $marker->identity_hash);
            $this->assertBusinessError(fn () => $this->loginVia($provider, $credential), ErrorCode::ACCOUNT_BANNED, 403);
            $this->assertBusinessError(fn () => $this->auth->register($staleTickets[$provider], '1.0', '1.0'), ErrorCode::ACCOUNT_BANNED, 403);

            $otherProvider = $provider === 'qq' ? 'wechat' : 'qq';
            $other = $this->registerVia($otherProvider, 'normal');
            $otherId = $other['user']['id'];
            $otherSid = $this->sidOf($other);
            $bind = $this->auth->createChallenge($provider, TicketStore::PURPOSE_BIND, $otherId, $otherSid)['challenge'];
            $reauth = $this->reauthTicket($other, $otherProvider, 'normal');
            $this->assertBusinessError(
                fn () => $this->account->bind($otherId, $otherSid, $provider, $reauth, $bind, $credential),
                ErrorCode::ACCOUNT_BANNED, 403,
            );
        }
        $this->assertSame(2, self::rowCount('users'), '被封禁的注册尝试不能创建用户');
        $this->assertSame(2, self::rowCount('user_social_identities'), '被封禁的绑定尝试不能留下绑定');
        $this->assertSame(2, self::rowCount('user_refresh_tokens'), '被封禁的注册尝试不能创建会话');

        // 将微信标记移到数据库当前时间之前，验证自然到期与手动申诉两条路径。
        BannedIdentityMarker::query()->where('identity_type', 'wechat')->update([
            'expires_at' => DB::raw("NOW() - INTERVAL '1 second'"),
        ]);
        $this->assertNotSame($userId, $this->registerVia()['user']['id']);
        $this->assertBusinessError(fn () => $this->loginVia('qq', 'alice-qq'), ErrorCode::ACCOUNT_BANNED, 403);

        $this->facade->unbanUser($userId);
        $this->assertFalse($this->facade->isUserActive($userId));
        $this->assertSame(['qq'], BannedIdentityMarker::query()->whereNotNull('lifted_at')->pluck('identity_type')->all());
        $this->assertNotSame($userId, $this->registerVia('qq', 'alice-qq')['user']['id']);
    }

    public function testExpiredMarkerAllowsRegistrationAndIsNotLiftedAsActive(): void
    {
        // 有时限的标记仍在保留期内，但不会拦截已经没有绑定的身份。
        $markerId = UuidV7::generate();
        DB::table('banned_identity_markers')->insert([
            'id' => $markerId,
            'identity_type' => 'wechat',
            'identity_hash' => $this->bannedIdentities->hashSocial('wechat', 'stub-app-wechat', 'o-alice'),
            'reason' => 'temporary',
            'expires_at' => DB::raw("NOW() - INTERVAL '1 second'"),
            'created_at' => DB::raw("NOW() - INTERVAL '1 day'"),
        ]);
        $this->bannedIdentities->liftMarker($markerId);
        $this->assertNull(BannedIdentityMarker::query()->findOrFail($markerId)->lifted_at);
        $this->assertArrayHasKey('access_token', $this->registerVia());
    }
}
