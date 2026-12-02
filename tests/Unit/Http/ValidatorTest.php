<?php

declare(strict_types=1);

namespace tests\Unit\Http;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\support\Http\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use support\Request;

/**
 * 声明式校验边界：白名单、严格类型、可空补丁语义与统一错误信封。
 *
 * 这里锁住的是控制器赖以生存的行为契约：
 * - 规则之外的顶层字段一律拒绝（含显式 null）；
 * - gender 只认 JSON 整数 0 / 1 / 2 或 null，"1"、true、1.0 都不算；
 * - is_ephemeral 只认 JSON 布尔；
 * - 字符串拒绝控制字符；校验结果保留显式 null、缺省键不出现（PATCH 语义）。
 */
final class ValidatorTest extends TestCase
{
    private const string UUID = '019a1b2c-3d4e-7f80-9abc-def012345678';

    public function testReturnsValidatedFieldsOnlyAndKeepsExplicitNulls(): void
    {
        $data = Validator::validate([
            'nickname' => '雾港',
            'bio' => null,
            'gender' => 2,
        ], [
            'nickname' => ['filled', 'string', 'no_ctrl', 'max:32'],
            'bio' => ['nullable', 'string', 'no_ctrl_except_newline', 'max:255'],
            'gender' => ['nullable', 'strict_int', 'in:0,1,2'],
        ]);

        // 缺省字段不出现、显式 null 保留，适配 PATCH「缺省保留原值、null 清空」
        self::assertSame(['nickname' => '雾港', 'bio' => null, 'gender' => 2], $data);
    }

    public function testAbsentFieldsDoNotAppearInValidatedData(): void
    {
        $data = Validator::validate(['nickname' => '雾港'], [
            'nickname' => ['filled', 'string', 'max:32'],
            'bio' => ['nullable', 'string', 'max:255'],
            'is_ephemeral' => ['filled', 'strict_bool'],
        ]);

        self::assertSame(['nickname' => '雾港'], $data);
    }

    public function testRejectsUnknownFieldsIncludingExplicitNull(): void
    {
        try {
            Validator::validate(['nickname' => '雾港', 'is_admin' => null], ['nickname' => ['filled', 'string']]);
            self::fail('越权字段必须被拒绝');
        } catch (BusinessException $e) {
            self::assertSame(ErrorCode::INVALID_PARAM, $e->getCode());
            self::assertSame(400, $e->getHttpStatus());
            self::assertSame('存在不允许提交的字段', $e->getMessage());
        }
    }

    #[DataProvider('strictTypeCases')]
    public function testStrictTypeRulesRejectLooseScalarCoercion(array $data, array $rules, bool $expectedPass): void
    {
        if (!$expectedPass) {
            $this->expectInvalidParam();
        }

        $validated = Validator::validate($data, $rules);
        if ($expectedPass) {
            self::assertSame($data, $validated);
        }
    }

    public static function strictTypeCases(): iterable
    {
        $gender = ['nullable', 'strict_int', 'in:0,1,2'];
        yield 'gender as string' => [['gender' => '1'], ['gender' => $gender], false];
        yield 'gender as bool' => [['gender' => true], ['gender' => $gender], false];
        yield 'gender as float' => [['gender' => 1.0], ['gender' => $gender], false];
        yield 'gender out of range' => [['gender' => 3], ['gender' => $gender], false];
        yield 'gender as int' => [['gender' => 1], ['gender' => $gender], true];
        yield 'gender as null' => [['gender' => null], ['gender' => $gender], true];
        yield 'gender absent' => [[], ['gender' => $gender], true];

        $ephemeral = ['filled', 'strict_bool'];
        yield 'ephemeral as string' => [['is_ephemeral' => 'true'], ['is_ephemeral' => $ephemeral], false];
        yield 'ephemeral as int' => [['is_ephemeral' => 1], ['is_ephemeral' => $ephemeral], false];
        yield 'ephemeral as null' => [['is_ephemeral' => null], ['is_ephemeral' => $ephemeral], false];
        yield 'ephemeral as bool' => [['is_ephemeral' => true], ['is_ephemeral' => $ephemeral], true];
        yield 'ephemeral absent' => [[], ['is_ephemeral' => $ephemeral], true];
    }

    #[DataProvider('stringBoundaryCases')]
    public function testStringBoundaries(array $data, array $rules, bool $expectedPass, ?string $expectedValue = null): void
    {
        if (!$expectedPass) {
            $this->expectInvalidParam();
        }

        $validated = Validator::validate($data, $rules);
        if ($expectedPass) {
            self::assertSame($expectedValue, $validated['text'] ?? null);
        }
    }

    public static function stringBoundaryCases(): iterable
    {
        $required = ['required', 'string', 'no_ctrl', 'max:4'];
        yield 'required ok' => [['text' => '雾港'], ['text' => $required], true, '雾港'];
        yield 'required missing' => [[], ['text' => $required], false];
        yield 'required null' => [['text' => null], ['text' => $required], false];
        yield 'required empty string' => [['text' => ''], ['text' => $required], false];
        yield 'required whitespace only' => [['text' => '  '], ['text' => $required], false];
        yield 'required non-string' => [['text' => 42], ['text' => $required], false];
        yield 'required newline control char' => [['text' => "a\nb"], ['text' => $required], false];
        yield 'required DEL char' => [['text' => "a\x7fb"], ['text' => $required], false];
        yield 'required too long (multibyte)' => [['text' => '雾雾雾雾雾'], ['text' => $required], false];

        // 多行文本：允许换行，拒绝其余控制字符；显式 null 放行
        $multiline = ['nullable', 'string', 'no_ctrl_except_newline', 'max:255'];
        yield 'multiline allows newline' => [['text' => "第一行\n第二行"], ['text' => $multiline], true, "第一行\n第二行"];
        yield 'multiline rejects tab' => [['text' => "a\tb"], ['text' => $multiline], false];
        yield 'multiline allows explicit null' => [['text' => null], ['text' => $multiline], true, null];

        // 隐式 non_empty：可空字段拒绝空串、放行显式 null（入口先 trim，空白串到不了这里）
        $optionalText = ['nullable', 'string', 'non_empty', 'no_ctrl', 'max:32'];
        yield 'optional rejects empty' => [['text' => ''], ['text' => $optionalText], false];
        yield 'optional allows null' => [['text' => null], ['text' => $optionalText], true, null];
        yield 'optional absent' => [[], ['text' => $optionalText], true, null];

        // filled：显式 null 拒绝、缺省放行（PATCH 昵称语义）
        $filledText = ['filled', 'string', 'no_ctrl', 'max:32'];
        yield 'filled rejects explicit null' => [['text' => null], ['text' => $filledText], false];
        yield 'filled allows absent' => [[], ['text' => $filledText], true, null];
    }

    /**
     * 回归：illuminate/validation 把 '' / '   ' / "\t"（trim 后为空）视同空值，
     * 带 nullable 的字段若用非隐式规则会被整体跳过。所有严格规则注册为隐式规则后，
     * 这三类值必须仍被 strict_int / strict_bool / no_ctrl / uuid36 严格拒绝。
     */
    #[DataProvider('nullableFieldsWithEmptyValues')]
    public function testNullableFieldsStrictlyRejectEmptyAndWhitespaceValues(array $data, array $rules): void
    {
        $this->expectInvalidParam();

        Validator::validate($data, $rules);
    }

    public static function nullableFieldsWithEmptyValues(): iterable
    {
        $empties = ['empty string' => '', 'whitespace' => '   ', 'tab' => "\t"];
        foreach ($empties as $label => $empty) {
            yield "strict_int $label" => [
                ['gender' => $empty],
                ['gender' => ['nullable', 'strict_int', 'in:0,1,2']],
            ];
            yield "strict_bool $label" => [
                ['flag' => $empty],
                ['flag' => ['nullable', 'strict_bool']],
            ];
            yield "no_ctrl $label" => [
                ['text' => $empty],
                ['text' => ['nullable', 'string', 'no_ctrl']],
            ];
            yield "uuid36 $label" => [
                ['id' => $empty],
                ['id' => ['nullable', 'uuid36']],
            ];
        }
    }

    /** 空值语义的另一面：null / 缺省放行（PATCH 语义），合法原生值不受牵连 */
    public function testNullableFieldsKeepNullAbsenceAndLegitPrimitives(): void
    {
        $genderRules = ['gender' => ['nullable', 'strict_int', 'in:0,1,2']];
        self::assertSame(['gender' => null], Validator::validate(['gender' => null], $genderRules));
        self::assertSame([], Validator::validate([], $genderRules));
        self::assertSame(['gender' => 0], Validator::validate(['gender' => 0], $genderRules));
        self::assertSame(['gender' => 2], Validator::validate(['gender' => 2], $genderRules));

        $flagRules = ['flag' => ['nullable', 'strict_bool']];
        self::assertSame(['flag' => null], Validator::validate(['flag' => null], $flagRules));
        self::assertSame([], Validator::validate([], $flagRules));
        self::assertSame(['flag' => false], Validator::validate(['flag' => false], $flagRules));
        self::assertSame(['flag' => true], Validator::validate(['flag' => true], $flagRules));

        // 含内部空白与换行的多行文本不受 trim 语义牵连
        $bioRules = ['bio' => ['nullable', 'string', 'no_ctrl_except_newline', 'max:255']];
        self::assertSame(['bio' => "第一行\n第二行"], Validator::validate(['bio' => "第一行\n第二行"], $bioRules));
        self::assertSame(['bio' => '雾港 树洞'], Validator::validate(['bio' => '雾港 树洞'], $bioRules));
    }

    public function testUuid36RuleAcceptsCanonicalUuidOnly(): void
    {
        self::assertSame(
            ['id' => self::UUID],
            Validator::validate(['id' => self::UUID], ['id' => ['required', 'uuid36']]),
        );

        // 大小写保留
        $uppercase = strtoupper(self::UUID);
        self::assertSame(['id' => $uppercase], Validator::validate(['id' => $uppercase], ['id' => ['required', 'uuid36']]));

        foreach ([str_replace('-', '', self::UUID), self::UUID . 'x', 'not-a-uuid', 42] as $invalid) {
            try {
                Validator::validate(['id' => $invalid], ['id' => ['required', 'uuid36']]);
                self::fail('uuid36 必须拒绝 ' . var_export($invalid, true));
            } catch (BusinessException $e) {
                self::assertSame(ErrorCode::INVALID_PARAM, $e->getCode());
            }
        }
    }

    public function testNoCcRuleRejectsUnicodeControlCharacters(): void
    {
        // no_cc 拦截 Unicode Cc 控制字符（含 C1 区，如 U+0085），推送频道鉴权依赖它
        try {
            Validator::validate(['channel' => "private-user-\u{0085}"], ['channel' => ['required', 'string', 'no_cc']]);
            self::fail('no_cc 必须拒绝 C1 控制字符');
        } catch (BusinessException $e) {
            self::assertSame(ErrorCode::INVALID_PARAM, $e->getCode());
            self::assertSame(400, $e->getHttpStatus());
        }

        self::assertSame(
            ['channel' => 'private-user-ok'],
            Validator::validate(['channel' => 'private-user-ok'], ['channel' => ['required', 'string', 'no_cc']]),
        );
    }

    public function testFirstErrorMessageSurfacesWithFieldSpecificOverride(): void
    {
        $messages = [
            'gender.strict_int' => '性别取值无效',
            'gender.in' => '性别取值无效',
            'nickname.filled' => '昵称需为 1-32 个可见字符',
        ];

        try {
            Validator::validate(['gender' => '1'], ['gender' => ['nullable', 'strict_int', 'in:0,1,2']], $messages);
            self::fail('宽松类型必须被拒绝');
        } catch (BusinessException $e) {
            self::assertSame('性别取值无效', $e->getMessage());
        }

        try {
            Validator::validate(['gender' => 9], ['gender' => ['nullable', 'strict_int', 'in:0,1,2']], $messages);
            self::fail('越界取值必须被拒绝');
        } catch (BusinessException $e) {
            self::assertSame('性别取值无效', $e->getMessage());
        }

        try {
            Validator::validate(['nickname' => null], ['nickname' => ['filled', 'string', 'no_ctrl', 'max:32']], $messages);
            self::fail('显式 null 昵称必须被拒绝');
        } catch (BusinessException $e) {
            self::assertSame('昵称需为 1-32 个可见字符', $e->getMessage());
        }

        // 未覆盖的规则回落到内置中文默认文案
        try {
            Validator::validate([], ['provider' => ['required', 'string']], []);
            self::fail('缺失字段必须被拒绝');
        } catch (BusinessException $e) {
            self::assertSame('参数 provider 缺失或格式错误', $e->getMessage());
        }
    }

    public function testValidateJsonParsesStrictJsonBody(): void
    {
        $request = self::request('{"provider":"wechat","purpose":"login"}', 'application/json');
        $data = Validator::validateJson($request, [
            'provider' => ['required', 'string', 'max:16'],
            'purpose' => ['required', 'string', 'max:16'],
        ]);
        self::assertSame(['provider' => 'wechat', 'purpose' => 'login'], $data);

        // 结构化媒体类型同样可接受
        $structured = Validator::validateJson(
            self::request('{"nickname":"雾港"}', 'application/merge-patch+json'),
            ['nickname' => ['filled', 'string', 'max:32']],
        );
        self::assertSame(['nickname' => '雾港'], $structured);
    }

    #[DataProvider('invalidJsonRequests')]
    public function testValidateJsonRejectsNonJsonBodies(string $rawBody, ?string $contentType): void
    {
        $this->expectInvalidParam();

        Validator::validateJson(self::request($rawBody, $contentType), ['provider' => ['required', 'string']]);
    }

    public static function invalidJsonRequests(): iterable
    {
        yield 'form content type' => ['provider=wechat', 'application/x-www-form-urlencoded'];
        yield 'no content type' => ['{}', null];
        yield 'malformed json' => ['{bad json', 'application/json'];
        yield 'json null' => ['null', 'application/json'];
        yield 'json list' => ['[{"provider":"wechat"}]', 'application/json'];
        yield 'json string' => ['"provider"', 'application/json'];
        yield 'empty body' => ['', 'application/json'];
    }

    public function testValidationFailureThrowsInvalidParamWithFirstMessage(): void
    {
        try {
            // 多字段多规则失败：取第一条错误消息，错误码与 HTTP 状态固定
            Validator::validate(['provider' => 'WECHAT', 'purpose' => ''], [
                'provider' => ['required', 'string', 'regex:/^[a-z]{2,16}$/'],
                'purpose' => ['required', 'string', 'max:16'],
            ]);
            self::fail('校验必须失败');
        } catch (BusinessException $e) {
            self::assertSame(ErrorCode::INVALID_PARAM, $e->getCode());
            self::assertSame(400, $e->getHttpStatus());
            self::assertNotSame('', $e->getMessage());
        }
    }

    public function testFactoryIsReusedAcrossCalls(): void
    {
        // 常驻内存进程内工厂只构建一次：规则注册只发生一次，不随请求膨胀
        self::assertSame(Validator::factory(), Validator::factory());
    }

    private function expectInvalidParam(): void
    {
        $this->expectException(BusinessException::class);
        $this->expectExceptionCode(ErrorCode::INVALID_PARAM);
        $this->expectExceptionMessageMatches('/./');
    }

    private static function request(string $body, ?string $contentType): Request
    {
        require_once dirname(__DIR__, 3) . '/support/Request.php';

        $headers = "POST /v1/test HTTP/1.1\r\nHost: fogport.test\r\nContent-Length: " . strlen($body) . "\r\n";
        if ($contentType !== null) {
            $headers .= "Content-Type: $contentType\r\n";
        }

        return new Request($headers . "\r\n" . $body);
    }
}
