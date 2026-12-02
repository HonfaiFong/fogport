<?php

declare(strict_types=1);

namespace tests\Feature\Realtime;

use app\exception\ErrorCode;
use tests\Feature\Identity\IdentityTestCase;
use tests\Support\HttpKernel;
use tests\Support\HttpResponse;

final class PushAuthTest extends IdentityTestCase
{
    private const string PATH = '/v1/push/auth';

    public function testRequiresActiveJwtSession(): void
    {
        $kernel = HttpKernel::boot();
        $this->assertError($kernel->request('POST', self::PATH), 401, ErrorCode::UNAUTHORIZED);

        $session = $this->registerVia();
        $this->tokens->revoke($session['user']['id'], $this->sidOf($session));
        $this->assertError($kernel->request('POST', self::PATH, $this->authRequest($session)), 401, ErrorCode::TOKEN_REVOKED);

        $session = $this->loginVia();
        $this->ban($session['user']['id']);
        $this->assertError($kernel->request('POST', self::PATH, $this->authRequest($session)), 403, ErrorCode::ACCOUNT_BANNED);
    }

    public function testRejectsOtherPrivateAndPublicChannels(): void
    {
        $kernel = HttpKernel::boot();
        $session = $this->registerVia();
        $other = $this->registerVia(credential: 'bob');
        foreach (['private-user-' . $other['user']['id'], 'public-news'] as $channel) {
            $request = $this->authRequest($session, ['channel_name' => $channel]);
            $this->assertError($kernel->request('POST', self::PATH, $request), 403, ErrorCode::FORBIDDEN);
        }
    }

    public function testAcceptsJsonAndPusherFormAndReturnsRawSignature(): void
    {
        $kernel = HttpKernel::boot();
        $session = $this->registerVia();
        $request = $this->authRequest($session);
        $channel = $request['json']['channel_name'];
        $expected = HttpKernel::PUSH_APP_KEY . ':' . hash_hmac('sha256', "1.42:$channel", HttpKernel::PUSH_APP_SECRET);

        $form = [
            'token' => $session['access_token'],
            'contentType' => 'application/x-www-form-urlencoded; charset=UTF-8',
            'rawBody' => http_build_query($request['json']),
        ];
        foreach ([$request, $form] as $input) {
            $response = $kernel->request('POST', self::PATH, $input);
            self::assertSame(200, $response->status(), $response->rawBody());
            self::assertSame('application/json', $response->headers()['content-type']);
            self::assertSame(['auth' => $expected], $response->json());
        }
    }

    public function testRejectsInvalidInputInBothFormats(): void
    {
        $kernel = HttpKernel::boot();
        $session = $this->registerVia();
        foreach ([
            ['socket_id' => "1.42\n"], ['socket_id' => 42], ['socket_id' => '1.42.3'],
            ['channel_name' => "private-user-\u{0085}"], ['channel_name' => str_repeat('x', 129)],
            ['extra' => null],
        ] as $overrides) {
            $request = $this->authRequest($session, $overrides);
            $this->assertError($kernel->request('POST', self::PATH, $request), 400, ErrorCode::INVALID_PARAM);
        }

        $request = $this->authRequest($session);
        $body = http_build_query($request['json']);
        foreach (['socket_id[]=1.42', 'extra=', 'socket_id=bad', 'socket.id=9.9'] as $extra) {
            $response = $kernel->request('POST', self::PATH, [
                'token' => $request['token'],
                'contentType' => 'application/x-www-form-urlencoded',
                'rawBody' => "$body&$extra",
            ]);
            $this->assertError($response, 400, ErrorCode::INVALID_PARAM);
        }
    }

    public function testRateLimitIsSharedAcrossUserSessions(): void
    {
        $kernel = HttpKernel::boot();
        $first = $this->registerVia();
        $second = $this->loginVia();
        for ($i = 0; $i < 30; ++$i) {
            self::assertSame(200, $kernel->request('POST', self::PATH, $this->authRequest($first))->status());
        }

        $this->assertError($kernel->request('POST', self::PATH, $this->authRequest($second)), 429, ErrorCode::RATE_LIMITED);
    }

    public function testMissingCredentialsAndDisabledPushFailClosed(): void
    {
        $kernel = HttpKernel::boot();
        $request = $this->authRequest($this->registerVia());
        try {
            foreach (['PUSH_APP_KEY', 'PUSH_APP_SECRET'] as $key) {
                HttpKernel::configurePush([$key => '']);
                $this->assertError($kernel->request('POST', self::PATH, $request), 500, ErrorCode::INTERNAL_ERROR);
            }
            HttpKernel::configurePush(['WS_ENABLED' => 'false']);
            $this->assertError($kernel->request('POST', self::PATH, $request), 503, ErrorCode::INTERNAL_ERROR);
        } finally {
            HttpKernel::configurePush();
        }
    }

    public function testDemoAndOldTicketRoutesAreAbsent(): void
    {
        $kernel = HttpKernel::boot();
        foreach ([
            ['POST', '/plugin/webman/push/auth'],
            ['GET', '/plugin/webman/push/push.js'],
            ['POST', '/plugin/webman/push/hook'],
            ['POST', '/v1/ws/ticket'],
        ] as [$method, $path]) {
            $this->assertError($kernel->request($method, $path), 404, ErrorCode::NOT_FOUND);
        }
    }

    private function authRequest(array $session, array $overrides = []): array
    {
        return [
            'token' => $session['access_token'],
            'json' => $overrides + ['channel_name' => 'private-user-' . $session['user']['id'], 'socket_id' => '1.42'],
        ];
    }

    private function assertError(HttpResponse $response, int $status, int $code): void
    {
        self::assertSame($status, $response->status(), $response->rawBody());
        self::assertSame($code, $response->json()['code'] ?? null);
        self::assertArrayNotHasKey('auth', $response->json());
    }
}
