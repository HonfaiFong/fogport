<?php

/**
 * 开发种子：情绪之海示例板块（本地测试专用）。
 *
 * 仓库不含正式海文案与固定 ID（见 docs/specs/04-can.md），正式板块是运营配置数据，
 * 由部署时按产品确认的配置写入。本文件提供带明确开发标识的本地样例：
 * - id 使用 9001+ 的隔离段，避免与任何正式海 ID 相撞；
 * - slug 以 dev- 前缀开头，name 含「开发示例」字样。
 *
 * 使用：php webman seas:seed            （读本文件，幂等可重复）
 * 生产导入：把核准的运营配置另存为同结构的 PHP 文件后
 *           php webman seas:seed --file=<路径>
 * 命令只做「不存在才插入」：与既有 id/slug 冲突或内容不一致时整体报错退出，
 * 从不覆盖、从不改写现有海。
 */

return [
    [
        'id' => 9001,
        'slug' => 'dev-late-night',
        'name' => '开发示例·深夜情绪',
        'warning_banner' => '本地开发种子数据，非正式文案',
        'allow_real_only' => false,
        'sort_order' => 10,
    ],
    [
        'id' => 9002,
        'slug' => 'dev-work',
        'name' => '开发示例·工位树洞',
        'warning_banner' => null,
        'allow_real_only' => false,
        'sort_order' => 20,
    ],
    [
        'id' => 9003,
        'slug' => 'dev-real',
        'name' => '开发示例·真身广场',
        'warning_banner' => '本地开发种子数据，非正式文案',
        'allow_real_only' => true,
        'sort_order' => 30,
    ],
];
