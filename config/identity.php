<?php

/**
 * Identity 模块配置：第三方登录、双 Token 会话、一次性票据与限流。
 *
 * 只有密钥 / 凭据与部署环境差异（代理拓扑）走 .env；协议版本、TTL、限流阈值等
 * 产品决策都是固定值，调整直接改这里。
 * 第三方平台的 AppID / Secret 只来自服务端环境变量；enabled 是保护开关，
 * 平台未经真机验收前保持 false，对外统一表现为「该登录方式暂不可用」。
 * 停止使用某个平台：把它的 enabled 置为 false 即可，已绑定数据保留，不影响其他平台登录。
 */

return [
    // 协议与隐私政策的当前版本；注册时客户端必须回传完全一致的版本号，否则 400（TERMS_VERSION_MISMATCH）
    'terms_version' => '1.0',
    'privacy_version' => '1.0',

    // 新用户默认昵称；默认头像由客户端内置，不拉取第三方昵称 / 头像
    'default_nickname' => '雾港用户',

    // 单用户常驻分身上限
    'persona_max_count' => 5,

    // 一次性票据（挑战 / 注册 / 重新验证 / 注销）有效期，秒
    'ticket_ttl' => 300,

    // 独立的封禁标记 HMAC 密钥，至少 32 字节。必须长期稳定保存。
    'ban_marker_secret' => env('IDENTITY_BAN_MARKER_SECRET', ''),

    // 单帖身份 scoped_token 的独立 HMAC 密钥（HmacSigner::scopedToken 用），至少 32 字节。必须长期稳定保存。
    'scoped_token_secret' => env('SCOPED_TOKEN_SECRET', ''),

    'jwt' => [
        // HS256 签名密钥；为空时拒绝签发（启动后鉴权接口直接 500，避免用空密钥上线）
        'secret' => env('JWT_ACCESS_SECRET', ''),
        'issuer' => 'fogport',
        'audience' => 'fogport-app',
        // Access Token 有效期，秒
        'access_ttl' => 900,
        // 会话固定上限，秒；Refresh Token 轮换时不顺延
        'refresh_ttl' => 2592000,
    ],

    // 限流阈值（次数 / 窗口秒）。challenge 与凭据交换类接口都必须被覆盖
    'rate_limit' => [
        'push_auth' => ['limit' => 30, 'window' => 60],
        'challenge' => ['limit' => 30, 'window' => 60],
        'exchange' => ['limit' => 20, 'window' => 60],
        'register' => ['limit' => 10, 'window' => 60],
        'refresh' => ['limit' => 60, 'window' => 60],
        // 受信代理（IP 或 CIDR，逗号分隔）。只有来自这些地址的请求才采信 X-Forwarded-For；
        // 留空时一律按 TCP 连接的对端 IP 限流，反向代理后面的所有客户端会共用一个计数
        'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('IDENTITY_TRUSTED_PROXIES', ''))))),
    ],

    'social' => [
        'providers' => [
            'wechat' => [
                // 微信开放平台「移动应用」的 AppID / AppSecret
                'enabled' => filter_var(env('IDENTITY_WECHAT_ENABLED', false), FILTER_VALIDATE_BOOL),
                'app_id' => env('WECHAT_APP_ID', ''),
                'secret' => env('WECHAT_APP_SECRET', ''),
            ],
            'qq' => [
                // QQ 互联「移动应用」的 AppID；OpenID 接口只需 access_token，不需要 AppKey
                'enabled' => filter_var(env('IDENTITY_QQ_ENABLED', false), FILTER_VALIDATE_BOOL),
                'app_id' => env('QQ_APP_ID', ''),
            ],
        ],
        // 上游连接 / 读超时，秒；超时后不重试，由客户端重新发起授权
        'connect_timeout' => 3,
        'timeout' => 5,
        'max_conn_per_addr' => 64,
    ],
];
