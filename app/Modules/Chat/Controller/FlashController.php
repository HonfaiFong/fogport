<?php

declare(strict_types=1);

namespace app\Modules\Chat\Controller;

use app\Modules\Chat\Service\FlashService;
use app\support\ApiResponse;
use app\support\Http\Validator;
use support\Request;
use support\Response;

final readonly class FlashController
{
    private const array SOCKET = ['required', 'string', 'max:64', 'regex:/\A[0-9]+\.[0-9]+\z/'];

    public function __construct(private FlashService $flash)
    {
    }

    public function tags(Request $request): Response
    {
        return ApiResponse::ok($request, ['tags' => config('chat.flash_tags')]);
    }

    public function join(Request $request): Response
    {
        $data = Validator::validateJson($request, [
            'client_request_id' => ['required', 'uuid36'],
            'socket_id' => self::SOCKET,
            'tag' => ['required', 'string', 'in:' . implode(',', config('chat.flash_tags'))],
        ]);

        return ApiResponse::ok($request, $this->flash->join($request->requireIdentity(), $data), 202);
    }

    public function status(Request $request, string $id): Response
    {
        return ApiResponse::ok($request, $this->flash->status($request->requireIdentity()['user_id'], $id));
    }

    public function cancel(Request $request, string $id): Response
    {
        return ApiResponse::ok($request, $this->flash->cancel($request->requireIdentity()['user_id'], $id));
    }

    public function leave(Request $request, string $id): Response
    {
        Validator::validateJson($request, []);

        return ApiResponse::ok($request, $this->flash->leave($request->requireIdentity()['user_id'], $id));
    }

    public function reconnect(Request $request, string $id): Response
    {
        $data = Validator::validateJson($request, ['socket_id' => self::SOCKET]);

        return ApiResponse::ok($request, $this->flash->reconnect($request->requireIdentity(), $id, $data['socket_id']));
    }
}
