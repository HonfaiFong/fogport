<?php

/**
 * Safety 模块配置：设备指纹封禁、双向拉黑缓存、众包举报阈值、敏感词与限流。
 *
 * 只有设备指纹密钥走 .env（部署环境差异）；缓存 TTL、举报阈值、限流阈值与敏感词
 * 都是产品决策，调整直接改这里。详见 docs/specs/03-safety.md。
 */

return [
    // 设备指纹专用 HMAC 密钥，至少 32 字节。必须长期稳定保存；更换会使旧哈希失去匹配能力。
    'fingerprint_secret' => env('SAFETY_FINGERPRINT_SECRET', ''),

    // 双向拉黑关系缓存 fogport:block:rel:{user_id} 的 TTL，秒
    'block_cache_ttl' => 3600,

    // 同一目标的有效举报（status=1）权重累计达到该值时，在同一事务内触发自动处置
    'auto_moderation_threshold' => 100,

    // 敏感词全量列表（整体覆盖，非增量合并）。DFA 初筛前会做零宽去除 + 全半角归一化 + 小写，
    // 词与词之间的空白 / 标点干扰符在匹配中被跳过。命中统一 400 CONTENT_BLOCKED，不回显命中词。
    'sensitive_words' => [
        '赌博', '博彩', '下注', '开盘',
        '诈骗', '刷单', '兼职点赞', '做任务返现',
        '办证', '代开发票', '套现',
        '外挂', '私服', '代练',
        '毒品', '冰粉', '麻醉枪',
        '色情', '约炮', '援交',
    ],

    // 限流阈值（次数 / 窗口秒），全部按用户计数，须排在 AuthMiddleware 之后
    'rate_limit' => [
        'block' => ['limit' => 30, 'window' => 60],
        'report' => ['limit' => 20, 'window' => 60],
    ],
];
