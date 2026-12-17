<?php

/**
 * Can 模块配置：场景限流。
 *
 * 全部是产品决策的固定值，调整直接改这里，不走 .env。详见 docs/specs/04-can.md。
 * 内容长度边界（罐头 2000 可见字符、评论 500）是接口契约的一部分，
 * 固化在控制器校验规则与 docs/specs/04-can.md 中。
 */

return [
    // 限流阈值（次数 / 窗口秒），全部按用户计数，须排在 AuthMiddleware 之后
    'rate_limit' => [
        // 发布罐头
        'can' => ['limit' => 10, 'window' => 60],
        // 发表评论
        'comment' => ['limit' => 30, 'window' => 60],
        // 点赞 / 取消共鸣
        'like' => ['limit' => 60, 'window' => 60],
        // 随机捞罐
        'pick' => ['limit' => 30, 'window' => 60],
    ],

    // 随机捞罐候选池（Redis ZSET sea:pool:{sea_id}）投影与维护参数
    'pool' => [
        // 每批从池中按分数取出的候选上限（批内乱序取样，权限一律 PG 复核）
        'candidate_batch' => 200,
        // 捞取最多推进的批数（总扫描上限 = candidate_batch × candidate_batches，默认 3×200=600）；
        // 常见命中只读第一批，PG 全过滤 / 已 seen / 认领后不可见时在预算内推进
        'candidate_batches' => 3,
        // Crontab 每海修剪保留的最高分数量
        'keep_top' => 5000,
        // 已捞集合 fogport:user:seen:{user_id} 的 TTL（秒），只有实际认领新罐时续期
        'seen_ttl_seconds' => 604800,
        // 每小时修剪后按 updated_at 恢复「近期变更」罐头投影的窗口（分钟）
        'restore_window_minutes' => 120,
        // 按海重建时的分批大小
        'rebuild_chunk' => 500,
    ],

    // 跨海发现流（M8）：仅聚合运营明确允许跨海展示的海。空数组 = 不聚合（发现流为空页，
    // 绝不默认开放全部海）；带 warning_banner 的海首版强制排除（服务层过滤，配置了也不开放，
    // 预警海仍可从海目录进入）。sea_id 参数指向未知 / 未开放海时统一 404。
    'discovery' => [
        'allowed_sea_ids' => [],
    ],
];
