<?php

declare(strict_types=1);

namespace app\Modules\Safety\DTO;

/**
 * 载体解析结果：穿透马甲后的底层真实用户与脱敏上下文。
 *
 * displayLabel 必须是解析器给出的脱敏标签（如「一条罐头」），禁止携带对方昵称等可反推身份的信息。
 */
final readonly class ResolvedTarget
{
    public function __construct(
        public string $targetUserId,
        public string $sourceType,
        public string $sourceId,
        public string $displayLabel,
    ) {
    }
}
