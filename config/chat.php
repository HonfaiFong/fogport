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
];
