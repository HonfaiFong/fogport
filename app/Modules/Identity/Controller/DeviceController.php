<?php

declare(strict_types=1);

namespace app\Modules\Identity\Controller;

use app\Modules\Identity\Service\PushDeviceService;
use app\support\ApiResponse;
use app\support\Http\Validator;
use JsonException;
use support\Request;
use support\Response;

/**
 * 推送设备上报。
 *
 * PushDeviceService 为无状态单例，由容器经构造函数注入。
 */
final class DeviceController
{
    private const array PLATFORM = ['required', 'string', 'no_ctrl', 'max:16'];

    private const array VENDOR = ['required', 'string', 'no_ctrl', 'max:16'];

    private const array PUSH_TOKEN = ['required', 'string', 'no_ctrl', 'max:512'];

    private const array DEVICE_ID = ['required', 'string', 'no_ctrl', 'max:128'];

    public function __construct(private readonly PushDeviceService $devices)
    {
    }

    /** @throws JsonException */
    public function upsert(Request $request): Response
    {
        $data = Validator::validateJson($request, [
            'platform' => self::PLATFORM,
            'vendor' => self::VENDOR,
            'push_token' => self::PUSH_TOKEN,
            'device_id' => self::DEVICE_ID,
        ]);

        $identity = $request->requireIdentity();

        return ApiResponse::ok($request, $this->devices->upsert(
            $identity['user_id'],
            $identity['sid'],
            $data['platform'],
            $data['vendor'],
            $data['push_token'],
            $data['device_id'],
        ));
    }
}
