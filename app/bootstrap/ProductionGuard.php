<?php

declare(strict_types=1);

namespace app\bootstrap;

use Webman\Bootstrap;
use Workerman\Worker;

/**
 * 生产启动守卫（每个 Worker 进程启动时执行，APP_ENV=production 才生效）。
 *
 * 拒绝把「空密钥 / 开发占位值 / 开启的调试开关」带上生产：
 * - 校验 JWT、单帖匿名 HMAC（scoped_token）、封禁标记 HMAC、设备指纹 HMAC 四把密钥
 *   非空、≥32 字节且不是 .env.example 里的开发占位值；
 * - 校验数据库与 Redis 密码非空且不是开发占位值；
 * - 启用 WS（webman/push）时校验 PUSH_APP_KEY 非空非占位、PUSH_APP_SECRET 非空非占位且 ≥32 字节；
 * - 启用微信 / QQ 登录时校验对应 App ID（微信另含 App Secret）非空且非占位；
 * - APP_DEBUG=true 直接拒绝（config/app.php 的 debug）。
 *
 * 违反任意一条即在 Worker 启动时抛出异常，进程带完整清单退出——宁可拒绝启动，
 * 不可带弱密钥上线。Monitor 进程的关闭在 config/process.php 按同一 APP_ENV 处理。
 */
class ProductionGuard implements Bootstrap
{
    /** .env.example 中明确标注的开发占位值；生产出现任何一个即拒绝启动 */
    private const DEV_PLACEHOLDERS = [
        'change_me_app_secret_32bytes',
        'change_me_scoped_token_secret',
        'fogport_dev_pwd',
        'fogport_dev_secret',
    ];

    public static function start(?Worker $worker): void
    {
        if ((string) env('APP_ENV', 'local') !== 'production') {
            return;
        }

        $violations = self::violations([
            'debug' => (bool) config('app.debug'),
            'jwt_secret' => (string) config('identity.jwt.secret'),
            'scoped_token_secret' => (string) config('identity.scoped_token_secret'),
            'ban_marker_secret' => (string) config('identity.ban_marker_secret'),
            'fingerprint_secret' => (string) config('safety.fingerprint_secret'),
            'db_password' => (string) config('database.connections.pgsql.password'),
            'redis_password' => (string) config('redis.default.password'),
            'ws_enabled' => (bool) config('plugin.webman.push.app.enable', false),
            'push_app_key' => (string) config('plugin.webman.push.app.app_key'),
            'push_app_secret' => (string) config('plugin.webman.push.app.app_secret'),
            'wechat_enabled' => (bool) config('identity.social.providers.wechat.enabled', false),
            'wechat_app_id' => (string) config('identity.social.providers.wechat.app_id'),
            'wechat_app_secret' => (string) config('identity.social.providers.wechat.secret'),
            'qq_enabled' => (bool) config('identity.social.providers.qq.enabled', false),
            'qq_app_id' => (string) config('identity.social.providers.qq.app_id'),
        ]);

        if ($violations !== []) {
            throw new ProductionGuardException(
                "生产启动守卫拒绝启动（APP_ENV=production）：\n- " . implode("\n- ", $violations)
            );
        }
    }

    /**
     * 纯函数，便于单元测试：输入各配置项，返回违反项清单（空数组 = 通过）。
     *
     * @param array{debug: bool, jwt_secret: string, scoped_token_secret: string,
     *   ban_marker_secret: string, fingerprint_secret: string, db_password: string,
     *   redis_password: string, ws_enabled: bool, push_app_key: string, push_app_secret: string,
     *   wechat_enabled?: bool, wechat_app_id?: string, wechat_app_secret?: string,
     *   qq_enabled?: bool, qq_app_id?: string} $c
     * @return list<string>
     */
    public static function violations(array $c): array
    {
        $violations = [];

        if ($c['debug']) {
            $violations[] = 'APP_DEBUG 必须为 false，生产不得向客户端透出异常原文';
        }

        foreach ([
            'jwt_secret' => 'JWT_ACCESS_SECRET',
            'scoped_token_secret' => 'SCOPED_TOKEN_SECRET',
            'ban_marker_secret' => 'IDENTITY_BAN_MARKER_SECRET',
            'fingerprint_secret' => 'SAFETY_FINGERPRINT_SECRET',
        ] as $key => $label) {
            $violation = self::secretViolation($label, $c[$key]);
            if ($violation !== null) {
                $violations[] = $violation;
            }
        }

        foreach ([
            'db_password' => 'DB_PASSWORD',
            'redis_password' => 'REDIS_PASSWORD',
        ] as $key => $label) {
            $violation = self::credentialViolation($label, $c[$key]);
            if ($violation !== null) {
                $violations[] = $violation;
            }
        }

        if ($c['ws_enabled']) {
            if (($violation = self::credentialViolation('PUSH_APP_KEY', $c['push_app_key'], '启用 WS 时 ')) !== null) {
                $violations[] = $violation;
            }
            if (($violation = self::secretViolation('PUSH_APP_SECRET', $c['push_app_secret'], '启用 WS 时 ', '')) !== null) {
                $violations[] = $violation;
            }
        }

        if ($c['wechat_enabled'] ?? false) {
            if (($violation = self::credentialViolation('WECHAT_APP_ID', (string) ($c['wechat_app_id'] ?? ''), '启用微信登录时 ')) !== null) {
                $violations[] = $violation;
            }
            if (($violation = self::credentialViolation('WECHAT_APP_SECRET', (string) ($c['wechat_app_secret'] ?? ''), '启用微信登录时 ')) !== null) {
                $violations[] = $violation;
            }
        }

        if ($c['qq_enabled'] ?? false) {
            if (($violation = self::credentialViolation('QQ_APP_ID', (string) ($c['qq_app_id'] ?? ''), '启用 QQ 登录时 ')) !== null) {
                $violations[] = $violation;
            }
        }

        return $violations;
    }

    private static function secretViolation(
        string $label,
        string $value,
        string $prefix = '',
        string $emptySuffix = '（生产环境留空即拒绝启动）',
    ): ?string {
        $violation = self::credentialViolation($label, $value, $prefix, $emptySuffix);
        if ($violation !== null) {
            return $violation;
        }
        if (strlen($value) < 32) {
            return "{$prefix}{$label} 长度不足 32 字节";
        }

        return null;
    }

    private static function credentialViolation(
        string $label,
        string $value,
        string $prefix = '',
        string $emptySuffix = '',
    ): ?string {
        if (trim($value) === '') {
            return "{$prefix}{$label} 不能为空{$emptySuffix}";
        }
        if (in_array($value, self::DEV_PLACEHOLDERS, true)) {
            return "{$prefix}{$label} 仍是开发占位值，必须替换为强随机值";
        }

        return null;
    }
}
