<?php

namespace app\Modules\Identity\Controller;

use app\Modules\Identity\Service\AccountService;
use app\support\ApiResponse;
use app\support\Http\JsonInput;
use app\support\Http\Validator;
use JsonException;
use support\Request;
use support\Response;

/**
 * 真身自助：资料查看 / 修改、第三方绑定列表与绑定、注销。全部需要登录态。
 *
 * AccountService 为请求级绑定，由容器经构造函数注入。
 */
final class MeController
{
    /** PATCH 语义：filled 挡显式 null 与空串，缺省字段保留原值 */
    private const array NICKNAME = ['filled', 'string', 'no_ctrl', 'max:32'];

    /** 显式 null 允许清空；多行文本允许换行（\x0A），拒绝其余控制字符 */
    private const array BIO = ['nullable', 'string', 'no_ctrl_except_newline', 'max:255'];

    /** 只接受 JSON 整数 0 / 1 / 2 或 null：true、"1"、1.0 都不算 */
    private const array GENDER = ['nullable', 'strict_int', 'in:0,1,2'];

    private const array REAUTH_TICKET = ['required', 'string', 'no_ctrl', 'max:64'];

    private const array CHALLENGE = ['required', 'string', 'no_ctrl', 'max:64'];

    private const array CREDENTIAL = ['required', 'string', 'no_ctrl', 'max:512'];

    private const array PROFILE_MESSAGES = [
        'nickname.filled' => '昵称需为 1-32 个可见字符',
        'nickname.string' => '昵称需为 1-32 个可见字符',
        'nickname.no_ctrl' => '昵称需为 1-32 个可见字符',
        'nickname.max' => '昵称需为 1-32 个可见字符',
        'bio.string' => '简介需为不超过 255 个字符的文本',
        'bio.no_ctrl_except_newline' => '简介需为不超过 255 个字符的文本',
        'bio.max' => '简介需为不超过 255 个字符的文本',
        'gender.strict_int' => '性别取值无效',
        'gender.in' => '性别取值无效',
    ];

    public function __construct(private readonly AccountService $account)
    {
    }

    /**
     * GET /v1/me
     *
     * @throws JsonException
     */
    public function show(Request $request): Response
    {
        return ApiResponse::ok($request, $this->account->profile($request->requireIdentity()['user_id']));
    }

    /**
     * PATCH /v1/me：只允许 nickname / bio / gender，缺省字段保留原值
     *
     * @throws JsonException
     */
    public function update(Request $request): Response
    {
        $patch = Validator::validate(
            self::normalizeProfileText(JsonInput::body($request)),
            ['nickname' => self::NICKNAME, 'bio' => self::BIO, 'gender' => self::GENDER, 'avatar_media_id' => ['nullable', 'uuid36']],
            self::PROFILE_MESSAGES,
        );

        return ApiResponse::ok($request, $this->account->updateProfile($request->requireIdentity()['user_id'], $patch));
    }

    /**
     * DELETE /v1/me：需要与本会话绑定的重新验证票据
     *
     * @throws JsonException
     */
    public function destroy(Request $request): Response
    {
        $data = Validator::validateJson($request, ['reauth_ticket' => self::REAUTH_TICKET]);

        $identity = $request->requireIdentity();
        $this->account->delete($identity['user_id'], $identity['sid'], $data['reauth_ticket']);

        return ApiResponse::noContent($request);
    }

    /**
     * GET /v1/me/identities
     *
     * @throws JsonException
     */
    public function identities(Request $request): Response
    {
        return ApiResponse::ok($request, $this->account->identities($request->requireIdentity()['user_id']));
    }

    /**
     * POST /v1/me/identities/{provider}
     *
     * @throws JsonException
     */
    public function bind(Request $request, string $provider): Response
    {
        $provider = ProviderInput::name($provider);
        $credentialField = ProviderInput::credentialField($provider);
        $data = Validator::validateJson($request, [
            'reauth_ticket' => self::REAUTH_TICKET,
            'challenge' => self::CHALLENGE,
            $credentialField => self::CREDENTIAL,
        ]);
        $identity = $request->requireIdentity();

        return ApiResponse::ok($request, $this->account->bind(
            $identity['user_id'],
            $identity['sid'],
            $provider,
            $data['reauth_ticket'],
            $data['challenge'],
            $data[$credentialField],
        ));
    }

    /**
     * 文本字段先去首尾空白再校验：长度按修剪后的值检查；bio 修剪后为空按「清空」语义置 null。
     * 非字符串原样保留，交给 string 规则拒绝。
     */
    private static function normalizeProfileText(array $body): array
    {
        if (isset($body['nickname']) && is_string($body['nickname'])) {
            $body['nickname'] = trim($body['nickname']);
        }
        if (array_key_exists('bio', $body) && is_string($body['bio'])) {
            $bio = trim($body['bio']);
            // 允许换行，拒绝其余控制字符
            $body['bio'] = $bio === '' ? null : $bio;
        }

        return $body;
    }
}
