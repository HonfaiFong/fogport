<?php

namespace app\Modules\Identity\DTO;

use Carbon\CarbonImmutable;

/**
 * 一次会话签发的双 Token。
 *
 * refresh_expires_at 是会话创建时就固定的绝对上限（30 天），轮换时不会顺延。
 */
final readonly class IssuedTokens
{
    public function __construct(
        public string $accessToken,
        public int $expiresIn,
        public string $refreshToken,
        public CarbonImmutable $refreshExpiresAt,
    ) {
    }

    /** 登录 / 注册 / 刷新响应的 data 字段 */
    public function toArray(): array
    {
        return [
            'access_token' => $this->accessToken,
            'token_type' => 'Bearer',
            'expires_in' => $this->expiresIn,
            'refresh_token' => $this->refreshToken,
            'refresh_expires_at' => $this->refreshExpiresAt->utc()->toIso8601String(),
        ];
    }
}
