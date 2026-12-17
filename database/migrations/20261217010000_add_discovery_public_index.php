<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Can 模块（M8 跨海发现流）：跨海聚合专用部分索引。
 *
 * 发现流查询固定 visibility = 'PUBLIC' 且按 (created_at DESC, id DESC) 跨海 keyset 排序，
 * 既有 idx_cans_sea_created 以 sea_id 为前导列，无法直接服务 IN 多海排序
 * （隔离库 20 万行实测：两海覆盖 65% 时规划器退化为并行顺序扫描全表过滤
 * ≈2341 buffers / 25ms 首屏；深页与高拉黑场景同量级）。本部分索引按序扫描
 * 命中 21 行即止（实测首屏 / 深页 / 高拉黑均 ≤5 buffers，亚毫秒级）。
 *
 * 零评论部分索引（WHERE visibility='PUBLIC' AND allow_comment AND reply_count=0）经同批
 * 实测暂不落地：reply_count 参与索引键会让每条评论的计数增量退化为非 HOT 更新，
 * 加重最热写路径；unanswered 稀疏场景在缓冲命中下仍为毫秒级，留作观察后的备选项。
 *
 * down() 仅删除本次新增索引，不触碰既有索引；已有大表上线前需评估建索引写阻塞，按部署窗口执行。
 *
 * @noinspection PhpIllegalPsrClassPathInspection Phinx 根据迁移文件名查找全局类。
 */
final class AddDiscoveryPublicIndex extends AbstractMigration
{
    public function up(): void
    {
        $this->execute("CREATE INDEX idx_cans_discovery_public ON cans (created_at DESC, id DESC) WHERE visibility = 'PUBLIC'");
    }

    public function down(): void
    {
        $this->execute('DROP INDEX IF EXISTS idx_cans_discovery_public');
    }
}
