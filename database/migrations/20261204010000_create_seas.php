<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Can 模块：情绪之海。
 *
 * 设计要点：
 * - id 为 SMALLINT 正整数（业务固定枚举，非 UUIDv7；业务主键 UUIDv7 约定只针对用户生成的内容实体）
 * - slug 唯一，供路由 / 调试定位；sort_order 决定列表顺序
 * - 不关联 users：板块是运营配置数据，不是用户内容
 * - 板块集合与文案是产品决策数据：不在迁移里播种正式板块，由部署时按产品配置写入
 *   （集成测试使用隔离 fixture 自建板块，见 tests/Feature/Can）
 *
 * @noinspection PhpIllegalPsrClassPathInspection Phinx 根据迁移文件名查找全局类。
 */
final class CreateSeas extends AbstractMigration
{
    public function up(): void
    {
        $this->table('seas', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'smallinteger', ['null' => false])
            ->addColumn('slug', 'string', ['limit' => 32, 'null' => false])
            ->addColumn('name', 'string', ['limit' => 32, 'null' => false])
            ->addColumn('warning_banner', 'string', ['limit' => 255, 'null' => true, 'comment' => '顶部雷区预警文案'])
            ->addColumn('allow_real_only', 'boolean', ['default' => false, 'null' => false, 'comment' => '仅允许真身发言'])
            ->addColumn('sort_order', 'integer', ['default' => 0, 'null' => false])
            ->addIndex(['slug'], ['unique' => true, 'name' => 'uk_seas_slug'])
            ->create();

        $this->execute('ALTER TABLE seas ADD CONSTRAINT ck_seas_positive_id CHECK (id > 0)');
    }

    public function down(): void
    {
        $this->table('seas')->drop()->save();
    }
}
