<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Can 模块：评论。
 *
 * 设计要点：
 * - id 为应用层 UUIDv7；(can_id, author_user_id) 复合外键指向 can_participants：
 *   只允许本罐参加者发言（身份唯一来源），user_id 本身不单独建外键（跨模块零外键）
 * - (can_id, reply_to_id) 复合外键自引用 comments(can_id, id)：引用目标必须同罐；
 *   「同罐且当前用户可见 NORMAL」由应用层裁决（跨用户可见性不该写进约束）
 * - status: 1 NORMAL / 2 FOLDED（众包折叠）/ 3 DELETED；折叠与删除都是状态迁移，行保留
 * - 罐头的 reply_count = 该罐 status=NORMAL 的评论数，与评论增减 / 折叠同事务原子维护
 *
 * @noinspection PhpIllegalPsrClassPathInspection Phinx 根据迁移文件名查找全局类。
 */
final class CreateComments extends AbstractMigration
{
    public function up(): void
    {
        $this->table('comments', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'uuid', ['null' => false])
            ->addColumn('can_id', 'uuid', ['null' => false])
            ->addColumn('author_user_id', 'uuid', ['null' => false])
            ->addColumn('reply_to_id', 'uuid', ['null' => true])
            ->addColumn('content', 'text', ['null' => false])
            ->addColumn('status', 'smallinteger', ['null' => false, 'default' => 1])
            ->addColumn('created_at', 'timestamp', ['timezone' => true, 'null' => false])
            ->addIndex(['can_id', 'id'], ['unique' => true, 'name' => 'uk_comments_can_id_id'])
            ->addForeignKey('can_id', 'cans', 'id', [
                'delete' => 'RESTRICT',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_comments_can_id',
            ])
            ->addForeignKey(['can_id', 'author_user_id'], 'can_participants', ['can_id', 'user_id'], [
                'delete' => 'RESTRICT',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_comments_can_author_participant',
            ])
            ->create();

        // 自引用：引用目标必须同罐（复合外键到 (can_id, id) 唯一键；reply_to_id 为 NULL 时不生效）
        $this->table('comments')
            ->addForeignKey(['can_id', 'reply_to_id'], 'comments', ['can_id', 'id'], [
                'delete' => 'RESTRICT',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_comments_reply_same_can',
            ])
            ->save();

        $this->execute('ALTER TABLE comments ADD CONSTRAINT ck_comments_status CHECK (status IN (1, 2, 3))');

        // 旧→新 keyset 翻页（created_at ASC, id ASC），Phinx 建表 API 不表达列序，单独创建
        $this->execute('CREATE INDEX idx_comments_can_created ON comments (can_id, created_at, id)');
    }

    public function down(): void
    {
        $this->table('comments')->drop()->save();
    }
}
