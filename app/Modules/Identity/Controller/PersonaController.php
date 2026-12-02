<?php

declare(strict_types=1);

namespace app\Modules\Identity\Controller;

use app\Modules\Identity\Service\PersonaService;
use app\support\ApiResponse;
use app\support\Http\JsonInput;
use app\support\Http\Validator;
use JsonException;
use support\Request;
use support\Response;

/**
 * 分身卡管理。全部需要登录态。
 *
 * PersonaService 为无状态单例，由容器经构造函数注入。
 */
final class PersonaController
{
    /** 昵称内容（trim、长度、可见字符、控制字符）由 PersonaService::aliasName 统一把关 */
    private const array ALIAS_NAME_REQUIRED = ['required', 'string'];

    /** PATCH 语义：显式 null 视为格式错误，缺省字段保留原值 */
    private const array ALIAS_NAME_PATCH = ['filled', 'string'];

    /** 可空文本：显式 null 允许清空；空串与空白串拒绝（non_empty 为隐式规则，配合入口先做 trim） */
    private const array OPTIONAL_TEXT = ['nullable', 'string', 'non_empty', 'no_ctrl', 'max:32'];

    private const array IS_EPHEMERAL = ['filled', 'strict_bool'];

    private const array STORE_MESSAGES = [
        'alias_name.required' => '缺少分身昵称',
        'alias_name.string' => '分身昵称必须为字符串',
        'is_ephemeral.filled' => '参数 is_ephemeral 必须为布尔值',
    ];

    private const array PATCH_MESSAGES = [
        'alias_name.filled' => '分身昵称必须为字符串',
        'alias_name.string' => '分身昵称必须为字符串',
    ];

    public function __construct(private readonly PersonaService $personas)
    {
    }

    /** @throws JsonException */
    public function index(Request $request): Response
    {
        return ApiResponse::ok($request, ['personas' => $this->personas->listForUser($request->requireIdentity()['user_id'])]);
    }

    /** @throws JsonException */
    public function store(Request $request): Response
    {
        $data = Validator::validate(self::trimOptionalText(JsonInput::body($request)), [
            'alias_name' => self::ALIAS_NAME_REQUIRED,
            'avatar_code' => self::OPTIONAL_TEXT,
            'mood_tag' => self::OPTIONAL_TEXT,
            'is_ephemeral' => self::IS_EPHEMERAL,
        ], self::STORE_MESSAGES);

        return ApiResponse::ok($request, $this->personas->create(
            $request->requireIdentity()['user_id'],
            $data['alias_name'],
            $data['avatar_code'] ?? null,
            $data['mood_tag'] ?? null,
            $data['is_ephemeral'] ?? false,
        ), 201);
    }

    /** @throws JsonException */
    public function update(Request $request, string $personaId): Response
    {
        $data = Validator::validate(self::trimOptionalText(JsonInput::body($request)), [
            'alias_name' => self::ALIAS_NAME_PATCH,
            'avatar_code' => self::OPTIONAL_TEXT,
            'mood_tag' => self::OPTIONAL_TEXT,
        ], self::PATCH_MESSAGES);

        return ApiResponse::ok($request, $this->personas->update($request->requireIdentity()['user_id'], $personaId, $data));
    }

    public function destroy(Request $request, string $personaId): Response
    {
        $this->personas->delete($request->requireIdentity()['user_id'], $personaId);

        return ApiResponse::noContent($request);
    }

    /** 头像编码与情绪标签按 trim 后的值校验与存储；非字符串原样保留，交给 string 规则拒绝 */
    private static function trimOptionalText(array $body): array
    {
        foreach (['avatar_code', 'mood_tag'] as $field) {
            if (isset($body[$field]) && is_string($body[$field])) {
                $body[$field] = trim($body[$field], " \t\n\r\v\f");
            }
        }

        return $body;
    }
}
