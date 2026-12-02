<?php

namespace tests\Feature\Identity;

use JsonException;
use app\exception\ErrorCode;
use app\Modules\Identity\Service\TicketStore;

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

    /** @throws JsonException */
    public function testBannedAccountCanRequestAndConfirmDeletionWithoutGettingASession(): void
    {
        $session = $this->registerVia();
        $this->ban($session['user']['id']);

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
        $this->assertSame(0, self::rowCount('users'));
        $this->assertSame(0, self::rowCount('user_social_identities'));
        $this->assertSame(0, self::rowCount('user_refresh_tokens'));
        $this->assertBusinessError(fn () => $this->account->confirmDeletion($result['deletion_ticket']), ErrorCode::SOCIAL_TICKET_INVALID, 400);
    }
}
