<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Can 模块：共鸣（罐头点赞）。
 *
 * 设计要点：
 * - PK (can_id, user_id)：同一用户对同一罐头最多一条，重复点赞幂等
 * - can_id 同模块外键指向 cans；user_id 是指向 Identity 的跨模块逻辑标识（零外键）
 * - 点赞不建帖内身份（不写 can_participants）：共鸣是零压力轻互动，匿名视图不涉及作者身份
 * - 罐头的 like_count 只在实际插入 / 删除行时与行变更同事务原子增减
 *
 * @noinspection PhpIllegalPsrClassPathInspection Phinx 根据迁移文件名查找全局类。
 */
final class CreateCanLikes extends AbstractMigration
{
    public function up(): void
    {
        $this->table('can_likes', ['id' => false, 'primary_key' => ['can_id', 'user_id']])
            ->addColumn('can_id', 'uuid', ['null' => false])
            ->addColumn('user_id', 'uuid', ['null' => false])
            ->addColumn('created_at', 'timestamp', ['timezone' => true, 'null' => false])
            ->addForeignKey('can_id', 'cans', 'id', [
                'delete' => 'RESTRICT',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_can_likes_can_id',
            ])
            ->create();
    }

    public function down(): void
    {
        $this->table('can_likes')->drop()->save();
    }
}
