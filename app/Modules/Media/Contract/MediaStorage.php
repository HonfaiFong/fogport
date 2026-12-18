<?php

declare(strict_types=1);

namespace app\Modules\Media\Contract;

/** 仅可信服务端生成 key。下载必须限制实际字节数，删除不存在的对象视为成功。 */
interface MediaStorage
{
    public function upload(string $key, string $mime, int $size, int $ttl): array;

    public function read(string $key, int $limit): string;

    public function write(string $key, string $bytes, string $mime): void;

    public function delete(string $key): void;

    public function url(string $key, int $ttl): string;
}
