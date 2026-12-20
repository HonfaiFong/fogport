<?php

declare(strict_types=1);

namespace app\Modules\Media\Controller;

use app\Modules\Media\Service\MediaService;
use app\support\ApiResponse;
use app\support\Http\Validator;
use JsonException;
use support\Request;
use support\Response;

final readonly class MediaController
{
    public function __construct(private MediaService $service)
    {
    }

    /** @throws JsonException */
    public function presign(Request $request): Response
    {
        $data = Validator::validateJson($request, [
            'client_upload_id' => ['required', 'uuid36'],
            'purpose' => ['required', 'string', 'in:CHAT_VOICE,CHAT_IMAGE,AVATAR,CAN_IMAGE'],
            'mime' => ['required', 'string', 'in:image/jpeg,image/png,audio/mp4'],
            'size_bytes' => ['required', 'strict_int', 'integer', 'between:1,8388608'],
        ]);

        return ApiResponse::ok($request, $this->service->request($request->requireIdentity()['user_id'], $data), 201);
    }

    /** @throws JsonException */
    public function complete(Request $request, string $id): Response
    {
        Validator::validateJson($request, []);

        return ApiResponse::ok($request, $this->service->status($request->requireIdentity()['user_id'], $id, true), 202);
    }

    /** @throws JsonException */
    public function status(Request $request, string $id): Response
    {
        return ApiResponse::ok($request, $this->service->status($request->requireIdentity()['user_id'], $id));
    }
}
