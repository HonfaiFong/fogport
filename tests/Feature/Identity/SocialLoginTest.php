<?php

namespace tests\Feature\Identity;

use JsonException;
use app\exception\ErrorCode;
use app\Modules\Identity\Service\TicketStore;
use Illuminate\Support\Facades\DB;

/**
 * 第三方登录主流程：挑战、登录、注册、重放与封禁（真实 PostgreSQL + Redis，上游为桩）。
 */
final class SocialLoginTest extends IdentityTestCase
{
    /** @throws JsonException */
    public function testChallengeRejectsUnknownPurposeAndUnavailableProvider(): void
    {
        $this->assertBusinessError(
            fn () => $this->auth->createChallenge('wechat', 'admin', null, null),
            ErrorCode::INVALID_PARAM, 400,
        );
        $this->assertBusinessError(
            fn () => $this->auth->createChallenge('apple', TicketStore::PURPOSE_LOGIN, null, null),
            ErrorCode::SOCIAL_PROVIDER_UNAVAILABLE, 404,
        );
        $this->assertArrayHasKey('challenge', $this->auth->createChallenge('wechat', TicketStore::PURPOSE_LOGIN, null, null));
    }

    public function testBindAndReauthChallengesRequireAuthenticatedSession(): void
    {
        $this->assertBusinessError(
            fn () => $this->auth->createChallenge('wechat', TicketStore::PURPOSE_BIND, null, null),
            ErrorCode::UNAUTHORIZED, 401,
        );
        $this->assertBusinessError(
            fn () => $this->auth->createChallenge('wechat', TicketStore::PURPOSE_REAUTH, null, null),
            ErrorCode::UNAUTHORIZED, 401,
        );
    }

    /** @throws JsonException */
    public function testUnknownIdentityGetsRegistrationTicketAndNoTokens(): void
    {
        $challenge = $this->auth->createChallenge('wechat', TicketStore::PURPOSE_LOGIN, null, null)['challenge'];

        $result = $this->auth->socialLogin('wechat', $challenge, 'alice');

        $this->assertSame(['registration_ticket', 'expires_in'], array_keys($result));
        $this->assertSame(300, $result['expires_in']);
        $this->assertSame(0, self::rowCount('users'));
        $this->assertSame(0, self::rowCount('user_refresh_tokens'));
    }

    /** @throws JsonException */
    public function testChallengeIsSingleUseAndBoundToPurposeAndProvider(): void
    {
        $challenge = $this->auth->createChallenge('wechat', TicketStore::PURPOSE_LOGIN, null, null)['challenge'];

        $this->assertBusinessError(
            fn () => $this->auth->socialLogin('qq', $challenge, 'alice'),
            ErrorCode::SOCIAL_CHALLENGE_INVALID, 400, '平台不符的挑战必须被拒',
        );
        $this->assertBusinessError(
            fn () => $this->auth->socialLogin('wechat', $challenge, 'alice'),
            ErrorCode::SOCIAL_CHALLENGE_INVALID, 400, '被错误尝试过的挑战已经作废',
        );

        $challenge = $this->auth->createChallenge('wechat', TicketStore::PURPOSE_LOGIN, null, null)['challenge'];
        $this->assertArrayHasKey('registration_ticket', $this->auth->socialLogin('wechat', $challenge, 'alice'));
        $this->assertBusinessError(
            fn () => $this->auth->socialLogin('wechat', $challenge, 'alice'),
            ErrorCode::SOCIAL_CHALLENGE_INVALID, 400, '挑战重放必须被拒',
        );

        $challenge = $this->auth->createChallenge('wechat', TicketStore::PURPOSE_LOGIN, null, null)['challenge'];
        $this->assertBusinessError(
            fn () => $this->auth->socialLogin('wechat', $challenge, 'reject:bad-code'),
            ErrorCode::SOCIAL_CREDENTIAL_REJECTED, 400,
        );
        $this->assertBusinessError(
            fn () => $this->auth->socialLogin('wechat', $challenge, 'alice'),
            ErrorCode::SOCIAL_CHALLENGE_INVALID, 400, '上游失败的尝试同样作废挑战',
        );

        // 绑定用途的挑战不能拿来登录
        $session = $this->registerVia();
        $bindChallenge = $this->auth->createChallenge('qq', TicketStore::PURPOSE_BIND, $session['user']['id'], $this->sidOf($session))['challenge'];
        $this->assertBusinessError(
            fn () => $this->auth->socialLogin('qq', $bindChallenge, 'alice'),
            ErrorCode::SOCIAL_CHALLENGE_INVALID, 400, '用途不符',
        );
    }

    /** @throws JsonException */
    public function testBindChallengeIsBoundToUserAndSession(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $challenge = $this->auth->createChallenge('qq', TicketStore::PURPOSE_BIND, $userId, $this->sidOf($session))['challenge'];
        $otherSession = $this->loginVia();

        $this->assertNotSame($this->sidOf($session), $this->sidOf($otherSession));
        $this->assertBusinessError(
            fn () => $this->tickets->consumeChallenge($challenge, TicketStore::PURPOSE_BIND, 'qq', $userId, $this->sidOf($otherSession)),
            ErrorCode::SOCIAL_CHALLENGE_INVALID, 400, '同一用户的另一会话不能使用',
        );
        $this->assertBusinessError(
            fn () => $this->tickets->consumeChallenge($challenge, TicketStore::PURPOSE_BIND, 'qq', $userId, $this->sidOf($session)),
            ErrorCode::SOCIAL_CHALLENGE_INVALID, 400, '被错误尝试过的挑战已经作废',
        );
    }

    /** @throws JsonException */
    public function testRegisterCreatesUserBindingAndSessionTogether(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];

        $user = DB::table('users')->where('id', $userId)->first();
        $this->assertSame('雾港用户', $user->nickname);
        $this->assertSame(1, (int) $user->status);
        $this->assertSame(10, (int) $user->trust_score, '新用户信任分为默认的 10');
        $this->assertSame('1.0', $user->terms_version);
        $this->assertSame('1.0', $user->privacy_version);
        $this->assertNotNull($user->terms_accepted_at);

        $binding = DB::table('user_social_identities')->where('user_id', $userId)->first();
        $this->assertSame('wechat', $binding->provider);
        $this->assertSame('stub-app-wechat', $binding->app_id);
        $this->assertSame('o-alice', $binding->openid);

        $this->assertSame(1, self::rowCount('user_refresh_tokens'));
        $this->assertSame($userId, $this->tokens->parseAccessToken($session['access_token'])[0]);
        // Refresh Token 只存 SHA-256，明文不落库
        $hash = DB::table('user_refresh_tokens')->value('token_hash');
        $this->assertSame(hash('sha256', $session['refresh_token']), $hash);
        $this->assertNotSame($session['refresh_token'], $hash);
    }

    /** @throws JsonException */
    public function testRegisterRejectsMismatchedTermsVersionsWithoutBurningTicket(): void
    {
        $challenge = $this->auth->createChallenge('wechat', TicketStore::PURPOSE_LOGIN, null, null)['challenge'];
        $ticket = $this->auth->socialLogin('wechat', $challenge, 'alice')['registration_ticket'];

        $this->assertBusinessError(fn () => $this->auth->register($ticket, '0.9', '1.0'), ErrorCode::TERMS_VERSION_MISMATCH, 400);
        $this->assertBusinessError(fn () => $this->auth->register($ticket, '1.0', '2.0'), ErrorCode::TERMS_VERSION_MISMATCH, 400);

        // 版本纠正后票据仍然有效
        $this->assertArrayHasKey('access_token', $this->auth->register($ticket, '1.0', '1.0')['data']);
        // 用过一次即作废
        $this->assertBusinessError(fn () => $this->auth->register($ticket, '1.0', '1.0'), ErrorCode::SOCIAL_TICKET_INVALID, 400);
    }

    /** @throws JsonException */
    public function testRegisteringAnIdentityAlreadyTakenReusesTheExistingAccount(): void
    {
        // 同一第三方身份拿到两张注册票据（例如登录与注册之间另一端先完成了注册）
        $tickets = [
            $this->loginVia()['registration_ticket'],
            $this->loginVia()['registration_ticket'],
        ];
        $first = $this->auth->register($tickets[0], '1.0', '1.0');
        $this->assertTrue($first['created'], '首次注册是新建账号');
        $userId = $first['data']['user']['id'];
        DB::table('users')->where('id', $userId)->update(['nickname' => '已改名']);

        $second = $this->auth->register($tickets[1], '1.0', '1.0');

        $this->assertFalse($second['created'], '同一身份再次注册复用已建立的账号，而不是 409');
        $this->assertSame($userId, $second['data']['user']['id']);
        $this->assertSame('已改名', $second['data']['user']['nickname'], '复用不能覆盖已有资料');
        $this->assertArrayHasKey('access_token', $second['data'], '复用账号照常签发会话');
        $this->assertSame(1, self::rowCount('users'), '不会出现第二个用户');
        $this->assertSame(1, self::rowCount('user_social_identities'));
        $this->assertSame(2, self::rowCount('user_refresh_tokens'), '两次注册各有一个会话');
    }

    /** @throws JsonException */
    public function testReusingAnExistingAccountStillChecksItsStatus(): void
    {
        $tickets = [
            $this->loginVia()['registration_ticket'],
            $this->loginVia()['registration_ticket'],
        ];
        $userId = $this->auth->register($tickets[0], '1.0', '1.0')['data']['user']['id'];
        $this->ban($userId);

        $this->assertBusinessError(fn () => $this->auth->register($tickets[1], '1.0', '1.0'), ErrorCode::ACCOUNT_BANNED, 403, '复用时同样校验账号状态');
        $this->assertSame(1, self::rowCount('user_refresh_tokens'), '被拒绝的复用不能签发会话');
    }

    /** @throws JsonException */
    public function testBannedUserCannotLoginButMutedUserCan(): void
    {
        $session = $this->registerVia();
        $this->ban($session['user']['id']);

        $this->assertBusinessError(fn () => $this->loginVia(), ErrorCode::ACCOUNT_BANNED, 403);
        $this->assertSame(1, self::rowCount('user_refresh_tokens'), '被封禁的登录尝试不能签发会话');

        DB::table('users')->update(['status' => 2]);
        $muted = $this->loginVia();
        $this->assertArrayHasKey('access_token', $muted);
        $this->assertSame($session['user'], $muted['user']);
    }

    /** @throws JsonException */
    public function testResponsesAndTokensExposeOnlyWhitelistedFields(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];

        $this->assertSame(
            ['id', 'nickname', 'avatar_url', 'bio', 'gender', 'created_at'],
            array_keys($session['user']),
        );
        $this->assertNull($session['user']['avatar_url']);
        $this->assertSame(['access_token', 'token_type', 'expires_in', 'refresh_token', 'refresh_expires_at', 'user'], array_keys($session));
        $this->assertSame(900, $session['expires_in']);

        $identities = $this->account->identities($userId);
        $this->assertSame(['provider', 'linked_at'], array_keys($identities['identities'][0]));

        $claims = json_decode(base64_decode(strtr(explode('.', $session['access_token'])[1], '-_', '+/')), true);
        ksort($claims);
        $this->assertSame(['aud', 'exp', 'iat', 'iss', 'sid', 'sub'], array_keys($claims));
        $this->assertSame($userId, $claims['sub']);

        $serialized = json_encode([$session, $identities, $claims]);
        foreach (['openid', 'app_id', 'token_hash', 'trust_score', 'is_guardian', 'phone_hash', 'o-alice', 'stub-app'] as $secret) {
            $this->assertStringNotContainsString($secret, $serialized, "出站数据不得包含 $secret");
        }
    }
}
