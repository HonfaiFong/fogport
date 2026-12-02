<?php

declare(strict_types=1);

namespace tests\Unit\Http;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\support\Http\JsonInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use support\Request;

final class JsonInputTest extends TestCase
{
    private const string UUID = '019a1b2c-3d4e-7f80-9abc-def012345678';

    public function testAcceptsJsonObjectsAndStructuredMediaTypes(): void
    {
        self::assertSame([], JsonInput::body(self::request('{}', 'application/json')));
        self::assertSame(
            ['name' => '雾港'],
            JsonInput::body(self::request('{"name":"雾港"}', 'Application/Merge-Patch+JSON; charset=UTF-8')),
        );
    }

    #[DataProvider('invalidRequests')]
    public function testRejectsInvalidRequestBody(string $body, ?string $contentType, string $message): void
    {
        $this->expectInvalidParam($message);

        JsonInput::body(self::request($body, $contentType));
    }

    public static function invalidRequests(): iterable
    {
        yield 'missing content type' => ['{}', null, '请求体必须使用 application/json'];
        yield 'form content type' => ['{}', 'application/x-www-form-urlencoded', '请求体必须使用 application/json'];
        yield 'non-application suffix' => ['{}', 'text/vendor+json', '请求体必须使用 application/json'];
        yield 'empty media type' => ['{}', ';application/json', '请求体必须使用 application/json'];
        yield 'malformed JSON' => ['{"name":', 'application/json', '请求体不是合法的 JSON'];
        yield 'empty body' => ['', 'application/json', '请求体不是合法的 JSON'];
        yield 'empty list' => ['[]', 'application/json', '请求体必须是 JSON 对象'];
        yield 'list' => ['[{}]', 'application/json', '请求体必须是 JSON 对象'];
        yield 'string' => ['"text"', 'application/json', '请求体必须是 JSON 对象'];
        yield 'number' => ['42', 'application/json', '请求体必须是 JSON 对象'];
        yield 'boolean' => ['true', 'application/json', '请求体必须是 JSON 对象'];
        yield 'null' => ['null', 'application/json', '请求体必须是 JSON 对象'];
    }

    public function testAcceptsAllowedFieldsAndUsesCharacterLength(): void
    {
        $body = ['nickname' => '雾港'];
        JsonInput::rejectUnknownFields($body, ['nickname', 'bio']);

        self::assertSame('雾港', JsonInput::requireString($body, 'nickname', 2));
    }

    public function testRejectsFieldsOutsideTheAllowlist(): void
    {
        $this->expectInvalidParam('存在不允许提交的字段');

        JsonInput::rejectUnknownFields(['nickname' => '雾港', 'status' => null], ['nickname']);
    }

    #[DataProvider('invalidStrings')]
    public function testRejectsInvalidStrings(array $body): void
    {
        $this->expectInvalidParam('参数 name 缺失或格式错误');

        JsonInput::requireString($body, 'name', 2);
    }

    public static function invalidStrings(): iterable
    {
        yield 'missing' => [[]];
        yield 'empty' => [['name' => '']];
        yield 'non-string' => [['name' => 42]];
        yield 'too long' => [['name' => '雾港湾']];
        yield 'ASCII control character' => [['name' => "a\n"]];
        yield 'DEL character' => [['name' => "a\x7f"]];
    }

    public function testAcceptsCanonicalUuidWithoutChangingCase(): void
    {
        $uppercase = strtoupper(self::UUID);
        self::assertSame(self::UUID, JsonInput::requireUuid(['id' => self::UUID], 'id'));
        self::assertSame($uppercase, JsonInput::requireUuid(['id' => $uppercase], 'id'));
    }

    #[DataProvider('invalidUuids')]
    public function testRejectsInvalidUuids(array $body): void
    {
        $this->expectInvalidParam('参数 id 缺失或格式错误');

        JsonInput::requireUuid($body, 'id');
    }

    public static function invalidUuids(): iterable
    {
        yield 'missing' => [[]];
        yield 'number' => [['id' => 123]];
        yield 'non-hex' => [['id' => '019a1b2c-3d4e-7f80-9abc-def01234567g']];
        yield 'compact' => [['id' => str_replace('-', '', self::UUID)]];
        yield 'braces' => [['id' => '{' . self::UUID . '}']];
        yield 'trailing newline' => [['id' => self::UUID . "\n"]];
    }

    private static function request(string $body, ?string $contentType): Request
    {
        require_once dirname(__DIR__, 3) . '/support/Request.php';

        $headers = "POST / HTTP/1.1\r\nHost: fogport.test\r\nContent-Length: " . strlen($body) . "\r\n";
        if ($contentType !== null) {
            $headers .= "Content-Type: $contentType\r\n";
        }

        return new Request($headers . "\r\n" . $body);
    }

    private function expectInvalidParam(string $message): void
    {
        $this->expectExceptionObject(new BusinessException(ErrorCode::INVALID_PARAM, $message, 400));
    }
}
