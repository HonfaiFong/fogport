<?php

namespace tests\Feature\Identity;

use JsonException;
use Random\RandomException;
use app\exception\ErrorCode;
use app\Modules\Identity\Service\TokenService;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\DB;
use tests\Support\IdentityTestApp;
use InvalidArgumentException;

/**
 * 会话与双 Token：刷新轮换、退出 / 封禁后失效、Access Token 校验（真实 PostgreSQL + Redis）。
 */
final class SessionTest extends IdentityTestCase
{
    /** @throws JsonException */
    public function testRefreshRotatesHashAndKeepsOriginalExpiry(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $sid = $this->sidOf($session);
        $expiresBefore = DB::table('user_refresh_tokens')->where('id', $sid)->value('expires_at');

        $refreshed = $this->tokens->refresh($session['refresh_token']);

        $this->assertNotSame($session['refresh_token'], $refreshed->refreshToken);
        // sid 不变：仍是同一个会话，只是换了凭据
        $this->assertSame($sid, $this->tokens->parseAccessToken($refreshed->accessToken)[1]);
        $this->assertSame($userId, $this->tokens->authenticate($refreshed->accessToken)[0]);
        $row = DB::table('user_refresh_tokens')->where('id', $sid)->first();
        $this->assertSame(hash('sha256', $refreshed->refreshToken), $row->token_hash);
        $this->assertSame($expiresBefore, $row->expires_at, '会话上限固定，轮换不顺延');
        $this->assertSame(1, self::rowCount('user_refresh_tokens'));
        // 旧 Refresh Token 立即失效，新的可以继续用
        $this->assertBusinessError(fn () => $this->tokens->refresh($session['refresh_token']), ErrorCode::TOKEN_REVOKED, 401);
        $again = $this->tokens->refresh($refreshed->refreshToken);
        $this->assertSame($sid, $this->tokens->parseAccessToken($again->accessToken)[1]);
    }

    public function testRefreshRejectsUnknownOrMalformedTokens(): void
    {
        $this->assertBusinessError(fn () => $this->tokens->refresh('not-a-token'), ErrorCode::TOKEN_REVOKED, 401);
        $this->assertBusinessError(fn () => $this->tokens->refresh(self::randomToken()), ErrorCode::TOKEN_REVOKED, 401);
    }

    /** @throws JsonException */
    public function testSessionStopsWorkingAfterLogout(): void
    {
        $session = $this->registerVia();

        $this->tokens->revoke($session['user']['id'], $this->sidOf($session));

        // 时间列必须带时区写入：应用时区（Asia/Shanghai）与数据库会话时区（UTC）不同，吊销时间与数据库当前时间相差应在分钟级
        /** @noinspection SqlNoDataSourceInspection 由隔离的 PostgreSQL 集成测试执行。 */
        $drift = (float) DB::selectOne('SELECT EXTRACT(EPOCH FROM (now() - revoked_at)) AS diff FROM user_refresh_tokens')->diff;
        $this->assertLessThan(120, abs($drift), "revoked_at 与数据库时间偏差 $drift 秒");

        $this->assertBusinessError(
            fn () => $this->tokens->authenticate($session['access_token']),
            ErrorCode::TOKEN_REVOKED, 401, '退出后旧 Access Token 的下一次请求必须失败',
        );
        $this->assertBusinessError(fn () => $this->tokens->refresh($session['refresh_token']), ErrorCode::TOKEN_REVOKED, 401);
    }

    /** @throws JsonException */
    public function testLogoutAllEndsEverySession(): void
    {
        $first = $this->registerVia();
        $second = $this->loginVia();
        $this->assertSame($first['user']['id'], $second['user']['id']);

        $this->tokens->revokeAll($first['user']['id']);

        foreach ([$first, $second] as $session) {
            $this->assertBusinessError(fn () => $this->tokens->authenticate($session['access_token']), ErrorCode::TOKEN_REVOKED, 401);
            $this->assertBusinessError(fn () => $this->tokens->refresh($session['refresh_token']), ErrorCode::TOKEN_REVOKED, 401);
        }
        $this->assertSame(0, DB::table('user_refresh_tokens')->whereNull('revoked_at')->count());
    }

    /** @throws JsonException */
    public function testSessionStopsWorkingAfterBan(): void
    {
        $session = $this->registerVia();
        $this->assertSame($session['user']['id'], $this->tokens->authenticate($session['access_token'])[0]);

        $this->ban($session['user']['id']);

        $this->assertBusinessError(fn () => $this->tokens->authenticate($session['access_token']), ErrorCode::ACCOUNT_BANNED, 403);
        $this->assertBusinessError(fn () => $this->tokens->refresh($session['refresh_token']), ErrorCode::ACCOUNT_BANNED, 403);
    }

    /** @throws JsonException */
    public function testAccessTokenValidation(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $jwt = IdentityTestApp::config()['jwt'];

        // 被篡改的签名
        $tampered = substr($session['access_token'], 0, -3) . 'abc';
        $this->assertBusinessError(fn () => $this->tokens->authenticate($tampered), ErrorCode::UNAUTHORIZED, 401, '篡改签名');
        // 已过期
        $expired = TokenService::fromConfig(['access_ttl' => -10] + $jwt)->issueSession($userId);
        $this->assertBusinessError(fn () => $this->tokens->authenticate($expired->accessToken), ErrorCode::TOKEN_EXPIRED, 401, '过期');
        // 其他密钥签发
        $foreign = TokenService::fromConfig(['secret' => str_repeat('k', 32) . '-another-secret'] + $jwt)->issueSession($userId);
        $this->assertBusinessError(fn () => $this->tokens->authenticate($foreign->accessToken), ErrorCode::UNAUTHORIZED, 401, '其他密钥');
        // 签发方不符
        foreach ([['issuer' => 'someone-else'], ['audience' => 'another-app']] as $override) {
            $token = TokenService::fromConfig($override + $jwt)->issueSession($userId)->accessToken;
            $this->assertBusinessError(fn () => $this->tokens->authenticate($token), ErrorCode::UNAUTHORIZED, 401, implode(',', array_keys($override)));
        }
        // 其他签名算法（HS384 要求更长的密钥，这里只是为了造出一个 alg 不是 HS256 的合法 JWT）
        $now = time();
        $hs384 = JWT::encode(['iss' => $jwt['issuer'], 'aud' => $jwt['audience'], 'sub' => $userId, 'sid' => 'x', 'iat' => $now, 'exp' => $now + 60], str_pad($jwt['secret'], 48, 'x'), 'HS384');
        $this->assertBusinessError(fn () => $this->tokens->authenticate($hs384), ErrorCode::UNAUTHORIZED, 401, 'HS384');
        $none = JWT::urlsafeB64Encode(json_encode(['typ' => 'JWT', 'alg' => 'none'])) . '.' . JWT::urlsafeB64Encode(json_encode(['sub' => $userId, 'sid' => 'x', 'exp' => $now + 60])) . '.';
        $this->assertBusinessError(fn () => $this->tokens->authenticate($none), ErrorCode::UNAUTHORIZED, 401, 'alg=none');

        // 用正确密钥签发、但声明不满足要求的 Token 同样不能通过，而且必须在打到数据库之前被拒绝
        $sid = $this->sidOf($session);
        $valid = ['iss' => $jwt['issuer'], 'aud' => $jwt['audience'], 'sub' => $userId, 'sid' => $sid, 'iat' => $now, 'exp' => $now + 60];
        $signed = fn (array $claims): string => JWT::encode($claims, $jwt['secret'], 'HS256');
        $this->assertSame($userId, $this->tokens->authenticate($signed($valid))[0], '基准：满足要求的声明可以通过');
        foreach ([
            '缺少 exp' => array_diff_key($valid, ['exp' => 1]),
            'exp 是字符串' => ['exp' => (string) ($now + 60)] + $valid,
            'exp 已过期' => ['exp' => $now - 60] + $valid,
            'sub 不是 UUID' => ['sub' => 'not-a-uuid'] + $valid,
            'sid 不是 UUID' => ['sid' => "x' OR 1=1 --"] + $valid,
            '缺少 sub' => array_diff_key($valid, ['sub' => 1]),
            '缺少 sid' => array_diff_key($valid, ['sid' => 1]),
        ] as $label => $claims) {
            $code = $label === 'exp 已过期' ? ErrorCode::TOKEN_EXPIRED : ErrorCode::UNAUTHORIZED;
            $this->assertBusinessError(fn () => $this->tokens->authenticate($signed($claims)), $code, 401, $label);
        }
    }

    /** @throws JsonException */
    public function testBannedRefreshIsRejectedWithoutWritingAnything(): void
    {
        $session = $this->registerVia();
        $userId = $session['user']['id'];
        $hashBefore = DB::table('user_refresh_tokens')->where('id', $this->sidOf($session))->value('token_hash');

        $this->ban($userId);
        $this->assertBusinessError(fn () => $this->tokens->refresh($session['refresh_token']), ErrorCode::ACCOUNT_BANNED, 403);
        $this->assertSame($hashBefore, DB::table('user_refresh_tokens')->where('id', $this->sidOf($session))->value('token_hash'), '封禁拒绝不能留下哈希轮换的写入');

        // 旧 Refresh Token 原样可用：说明被拒绝的刷新确实没有动过它
        DB::table('users')->where('id', $userId)->update(['status' => 1]);
        $refreshed = $this->tokens->refresh($session['refresh_token']);
        $this->assertSame(hash('sha256', $refreshed->refreshToken), DB::table('user_refresh_tokens')->where('id', $this->sidOf($session))->value('token_hash'));
    }

    public function testMissingOrShortJwtSecretIsRefusedAtConstruction(): void
    {
        $jwt = IdentityTestApp::config()['jwt'];

        try {
            TokenService::fromConfig(['secret' => ''] + $jwt);
            $this->fail('空密钥必须被拒绝');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('未配置', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('32 字节');
        TokenService::fromConfig(['secret' => 'too-short-secret'] + $jwt);
    }

    /** @throws RandomException */
    private static function randomToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
