<?php

declare(strict_types=1);

namespace app\support\Http;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory as ValidationFactory;
use Ramsey\Uuid\Uuid;
use support\Request;

/**
 * 声明式请求校验（illuminate/validation），控制器边界的唯一入参防线。
 *
 * - 白名单：规则数组之外的顶层字段一律拒绝（含显式 null），与 JsonInput 的严格边界一致
 * - 严格类型：内置 strict_int / strict_bool / no_ctrl / no_ctrl_except_newline / uuid36 / no_cc / non_empty
 *   等规则，拒绝 "1"、true、1.0 之类的宽松类型转换与控制字符
 * - 失败统一抛 BusinessException(INVALID_PARAM, 第一条错误消息, 400)，由全局 Handler 生成错误信封
 * - 返回 validated()：只含声明过且出现在请求里的字段，显式 null 保留、缺省键不出现，适配 PATCH 补丁
 *
 * 默认错误消息经 ArrayLoader 内置（零文件加载），形如「参数 X 缺失或格式错误」；
 * 字段级差异（如「性别取值无效」）由调用方按 `字段.规则` 传入 $messages 覆盖。
 */
final class Validator
{
    /** ASCII 控制字符（含 DEL）：合法 UTF-8 多字节序列不会出现这些单字节，字节级匹配即可 */
    private const string CONTROL_CHARS = '/[\x00-\x1F\x7F]/';

    /** 允许换行（\x0A）的多行文本控制字符边界，用于简介等富文本字段 */
    private const string CONTROL_CHARS_KEEP_NEWLINE = '/[\x00-\x09\x0B-\x1F\x7F]/';

    /** Unicode Cc 控制字符（含 C1 区，如 U+0085），须按 UTF-8 码点匹配 */
    private const string CC_CHARS = '/\p{Cc}/u';

    private static ?ValidationFactory $factory = null;

    /**
     * 校验一组数据并返回通过校验的字段数组。
     *
     * @param array $data 已解析的请求数据（顶层键值）
     * @param array $rules 规则数组；键即字段白名单
     * @param array $messages 覆盖消息，键为 `字段.规则` 或 `规则`
     * @return array 通过校验的字段：显式 null 保留，缺省字段不出现
     * @throws BusinessException 校验失败（INVALID_PARAM / 400）
     */
    public static function validate(array $data, array $rules, array $messages = []): array
    {
        JsonInput::rejectUnknownFields($data, array_keys($rules));

        $validator = self::factory()->make($data, $rules, $messages);
        if ($validator->fails()) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, (string) $validator->errors()->first(), 400);
        }

        return $validator->validated();
    }

    /**
     * 先按 JsonInput 的严格边界解析 JSON 请求体，再做声明式校验。
     *
     * @throws BusinessException 媒体类型、JSON 合法性、白名单或规则失败（INVALID_PARAM / 400）
     */
    public static function validateJson(Request $request, array $rules, array $messages = []): array
    {
        return self::validate(JsonInput::body($request), $rules, $messages);
    }

    /** 进程内复用同一个工厂：规则注册只发生一次（Worker 常驻内存，工厂无请求态） */
    public static function factory(): ValidationFactory
    {
        return self::$factory ??= self::buildFactory();
    }

    private static function buildFactory(): ValidationFactory
    {
        $loader = new ArrayLoader();
        $loader->addMessages('zh_CN', 'validation', self::defaultMessages());

        $factory = new ValidationFactory(new Translator($loader, 'zh_CN'));

        // 所有自定义规则必须注册为隐式规则：illuminate/validation 把 '' / '   ' / "\t"（trim 后为空）
        // 一律视为空值，字段带 nullable 时非隐式规则会被整体跳过——extend() 注册的严格规则会被
        // 空串绕过，把 '' 打进数据库（gender 撞 SMALLINT 直接 500）。隐式规则统一语义：
        // 缺省键与显式 null 返回 true（交给 required / filled / nullable 裁决）；
        // 字段一旦出现且不为 null，即使是空串、纯空白、false、0 也严格执行类型 / 格式校验。
        // 字符串格式规则额外要求「有内容」（trim 后非空），保证空值只能走显式 null 语义。
        // 扩展闭包签名固定为 ($attribute, $value, $parameters)，按位置接收参数。
        $factory->extendImplicit('non_empty', static fn (string $attribute, mixed $value): bool => $value === null || self::isFilledText($value));
        $factory->extendImplicit('strict_int', static fn (string $attribute, mixed $value): bool => $value === null || is_int($value));
        $factory->extendImplicit('strict_bool', static fn (string $attribute, mixed $value): bool => $value === null || is_bool($value));
        $factory->extendImplicit('no_ctrl', static fn (string $attribute, mixed $value): bool => $value === null || self::isTextWithout($value, self::CONTROL_CHARS));
        $factory->extendImplicit('no_ctrl_except_newline', static fn (string $attribute, mixed $value): bool => $value === null || self::isTextWithout($value, self::CONTROL_CHARS_KEEP_NEWLINE));
        $factory->extendImplicit('uuid36', static fn (string $attribute, mixed $value): bool => $value === null || (is_string($value) && strlen($value) === 36 && Uuid::isValid($value)));
        $factory->extendImplicit('no_cc', static fn (string $attribute, mixed $value): bool => $value === null || self::isTextWithout($value, self::CC_CHARS));

        return $factory;
    }

    /** 非空且非纯空白（与 required / filled 的空值定义一致）；非字符串视为非空，类型交给 string 等规则 */
    private static function isFilledText(mixed $value): bool
    {
        return !is_string($value) || trim($value) !== '';
    }

    /** 有内容的字符串（trim 后非空）且不被 $pattern 命中 */
    private static function isTextWithout(mixed $value, string $pattern): bool
    {
        return is_string($value) && trim($value) !== '' && preg_match($pattern, $value) === 0;
    }

    /** 默认错误消息：保持 JsonInput 时代的文案风格，:attribute 为字段名 */
    private static function defaultMessages(): array
    {
        $missing = '参数 :attribute 缺失或格式错误';

        return [
            'required' => $missing,
            'filled' => $missing,
            'non_empty' => $missing,
            'string' => $missing,
            'strict_int' => $missing,
            'strict_bool' => '参数 :attribute 必须为布尔值',
            'no_ctrl' => $missing,
            'no_ctrl_except_newline' => $missing,
            'uuid36' => $missing,
            'no_cc' => $missing,
            'regex' => '参数 :attribute 格式错误',
            'in' => '参数 :attribute 取值无效',
            'max' => [
                'numeric' => $missing,
                'file' => $missing,
                'string' => $missing,
                'array' => $missing,
            ],
        ];
    }
}
