<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * 双向拉黑关系。复合主键 (blocker_user_id, blocked_user_id) 天然防重复，写入用
 * ON CONFLICT DO NOTHING 幂等；id 另有唯一索引供解除拉黑与列表游标定位。
 * 不建立指向 users 的外键：跨模块零外键，账号注销后由 identity.user_deleted 事件驱动清理。
 *
 * @noinspection PhpIllegalPsrClassPathInspection Phinx 根据迁移文件名查找全局类。
 */
final class CreateUserBlocks extends AbstractMigration
{
    public function up(): void
    {
        $this->table('user_blocks', ['id' => false, 'primary_key' => ['blocker_user_id', 'blocked_user_id']])
            ->addColumn('id', 'uuid', ['null' => false])
            ->addColumn('blocker_user_id', 'uuid', ['null' => false])
            ->addColumn('blocked_user_id', 'uuid', ['null' => false])
            ->addColumn('source_context', 'jsonb', ['null' => false])
            ->addColumn('created_at', 'timestamp', ['timezone' => true, 'null' => false])
            ->addIndex(['id'], ['unique' => true, 'name' => 'uk_user_blocks_id'])
            ->addIndex(['blocked_user_id', 'blocker_user_id'], ['name' => 'idx_user_blocks_blocked_blocker'])
            ->create();

        // 分页索引带 DESC 排序，Phinx 建表 API 不表达列序，单独创建
        $this->execute('CREATE INDEX idx_user_blocks_blocker_created ON user_blocks (blocker_user_id, created_at DESC, id DESC)');
        $this->execute('ALTER TABLE user_blocks ADD CONSTRAINT ck_user_blocks_not_self CHECK (blocker_user_id <> blocked_user_id)');
    }

    public function down(): void
    {
        $this->table('user_blocks')->drop()->save();
    }
}
