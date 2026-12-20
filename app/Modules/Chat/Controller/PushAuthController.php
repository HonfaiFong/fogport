<?php

declare(strict_types=1);

namespace app\Modules\Chat\Controller;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\support\Http\JsonInput;
use app\support\Http\Validator;
use app\support\Realtime\Presence;
use RuntimeException;
use support\Request;
use support\Response;
use Webman\Push\Api;
use Webman\Push\PushException;

/**
 * 私有频道订阅鉴权（方案 A）。
 *
 * 同时支持 Pusher 客户端默认的 application/x-www-form-urlencoded 与标准 JSON 请求体：
 * 两种格式共享同一套字段白名单与声明式校验规则；成功按 Pusher 协议返回顶层 {"auth": "..."}，
 * 失败走全局统一错误信封。
 */
final class PushAuthController
{
    /** no_cc 拦截 Unicode Cc 控制字符（含 C1 区，如 U+0085）；socket_id 只允许 Pusher 的连接 ID 格式 */
    private const array RULES = [
        'channel_name' => ['required', 'string', 'no_ctrl', 'no_cc', 'max:128'],
        'socket_id' => ['required', 'string', 'no_ctrl', 'max:64', 'regex:/\A[0-9]+\.[0-9]+\z/'],
    ];

    private const array MESSAGES = [
        'channel_name.no_cc' => '频道或连接 ID 格式错误',
        'socket_id.regex' => '频道或连接 ID 格式错误',
    ];

    /** @throws PushException 推送服务 HTTP 调用失败 */
    public function auth(Request $request): Response
    {
        ['user_id' => $userId] = $request->requireIdentity();

        $data = Validator::validate($this->body($request), self::RULES, self::MESSAGES);
        $channelName = $data['channel_name'];
        if ($channelName !== "private-user-$userId") {
            throw new BusinessException(ErrorCode::FORBIDDEN, '', 403);
        }

        $push = config('plugin.webman.push.app');
        if (!$push || !$push['enable']) {
            throw new BusinessException(ErrorCode::INTERNAL_ERROR, '实时推送未启用', 503);
        }
        if ($push['app_key'] === '' || $push['app_secret'] === '') {
            throw new RuntimeException('实时推送密钥未配置');
        }

        Presence::authorize($userId, $request->requireIdentity()['sid'], $data['socket_id']);
        $api = new Api($push['api'], $push['app_key'], $push['app_secret']);

        return new Response(200, ['Content-Type' => 'application/json'], $api->socketAuth($channelName, $data['socket_id']));
    }

    /** Pusher 客户端默认发送 URL 编码表单；其余媒体类型一律按严格 JSON 边界解析 */
    private function body(Request $request): array
    {
        $mediaType = strtolower(trim(explode(';', $request->header('content-type', ''), 2)[0]));

        return $mediaType === 'application/x-www-form-urlencoded' ? $this->form($request) : JsonInput::body($request);
    }

    private function form(Request $request): array
    {
        // 逐项解码，避免 parse_str 改写字段名或用后一个值覆盖数组字段。
        $body = [];
        foreach (explode('&', $request->rawBody()) as $entry) {
            [$name, $value] = array_pad(explode('=', $entry, 2), 2, '');
            $name = urldecode($name);
            if (array_key_exists($name, $body)) {
                throw new BusinessException(ErrorCode::INVALID_PARAM, '请求字段重复', 400);
            }
            $body[$name] = urldecode($value);
        }

        return $body;
    }
}
