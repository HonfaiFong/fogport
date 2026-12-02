<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * 举报与众包自动处置记录。唯一约束 (reporter_id, target_type, target_id) 防重复举报；
 * 阈值判定由 pg_advisory_xact_lock(hashtextextended(target_id, 0)) 在事务内串行。
 * 不建立指向 users 的外键：reporter_id / target_user_id 是跨模块逻辑标识。
 *
 * @noinspection PhpIllegalPsrClassPathInspection Phinx 根据迁移文件名查找全局类。
 */
final class CreateReports extends AbstractMigration
{
    public function up(): void
    {
        $this->table('reports', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'uuid', ['null' => false])
            ->addColumn('reporter_id', 'uuid', ['null' => false])
            ->addColumn('target_type', 'string', ['limit' => 16, 'null' => false])
            ->addColumn('target_id', 'uuid', ['null' => false])
            ->addColumn('target_user_id', 'uuid', ['null' => false])
            ->addColumn('reason', 'string', ['limit' => 16, 'null' => false])
            ->addColumn('weight', 'smallinteger', ['null' => false])
            ->addColumn('status', 'smallinteger', ['null' => false, 'default' => 1])
            ->addColumn('created_at', 'timestamp', ['timezone' => true, 'null' => false])
            ->addColumn('updated_at', 'timestamp', ['timezone' => true, 'null' => true])
            ->addIndex(['reporter_id', 'target_type', 'target_id'], ['unique' => true, 'name' => 'uk_reports_reporter_target'])
            ->addIndex(['target_type', 'target_id', 'status'], ['name' => 'idx_reports_target_status'])
            ->create();

        // 按人聚合与复核队列的排序索引带 DESC，单独创建
        $this->execute('CREATE INDEX idx_reports_target_user_created ON reports (target_user_id, created_at DESC)');
        $this->execute('CREATE INDEX idx_reports_status_created ON reports (status, created_at DESC)');
    }

    public function down(): void
    {
        $this->table('reports')->drop()->save();
    }
}
