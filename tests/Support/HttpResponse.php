<?php

namespace tests\Support;

use Workerman\Protocols\Http\Response;

/**
 * 测试内核记录到的响应。
 */
final readonly class HttpResponse
{
    public function __construct(private Response $response)
    {
    }

    public function status(): int
    {
        return $this->response->getStatusCode();
    }

    /** @return array<string, string> 头名小写 */
    public function headers(): array
    {
        $headers = [];
        foreach ($this->response->getHeaders() as $name => $values) {
            $headers[strtolower($name)] = implode(', ', (array) $values);
        }

        return $headers;
    }

    public function rawBody(): string
    {
        return (string) $this->response->rawBody();
    }

    /** @return array|null 解码后的 JSON，非 JSON 时为 null */
    public function json(): ?array
    {
        $json = json_decode($this->rawBody(), true);

        return is_array($json) ? $json : null;
    }
}
