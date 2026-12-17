<?php

/**
 * Chat 模块配置：场景限流。
 *
 * 全部是产品决策的固定值，调整直接改这里。详见 docs/specs/05-chat.md。
 * 消息正文边界（2000 可见字符）与 client_msg_id 长度（64）是接口契约的一部分，
 * 固化在控制器校验规则与 docs/specs/05-chat.md 中。
 */

return [
    // 限流阈值（次数 / 窗口秒），全部按用户计数，须排在 AuthMiddleware 之后
    'rate_limit' => [
        // 从内容发起私聊
        'create' => ['limit' => 10, 'window' => 60],
        // 发送消息
        'send' => ['limit' => 60, 'window' => 60],
    ],

    // 消息撤回窗口（秒，自服务端创建时间起；已读不影响撤回）。
    // 经 MessageService::parseRecallWindowSeconds 严格校验（仅接受正整数，禁止布尔 / 数字字符串 / 浮点 / 非正值）
    'recall_window_seconds' => 120,

    // 撤回写开关：默认关闭——原文留存、举报前后处理与客户端兼容未确认前不开放真实撤回写入
    // （读端已就绪：历史占位与 SYSTEM_RECALL 控制消息始终可解析；本人已成功撤回的重试幂等不受开关影响）。
    // 经 MessageService::parseRecallEnabled 严格校验（仅接受布尔值），上线须先完成 05-chat.md 的上线前确认清单
    'recall_enabled' => false,
];
