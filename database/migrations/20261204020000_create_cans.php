<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Can 模块：罐头（情绪之海的帖子）。
 *
 * 设计要点：
 * - id 为应用层生成的 UUIDv7；sea_id 同模块外键（seas），author_user_id 是指向 Identity
 *   users 的跨模块逻辑标识——跨模块零外键，账号生命周期由 identity.user_deleted 事件驱动
 * - 作者身份（真身 / 分身、persona_id、单帖 scoped_token）的唯一来源是 can_participants，
 *   罐头本体只保留 author_user_id 作归属与过滤；楼主由 (author_user_id, participants.user_id) 推导
 * - visibility 枚举含 DELETED：作者删除是状态迁移（软删除），行保留供安全审计
 * - reply_count / like_count 非负（CHECK），与实际增减同事务原子变更
 * - updated_at 供捞罐池投影的「近期变更」增量修复（阶段 3）；媒体直传未接入，不预置 media_items
 *
 * @noinspection PhpIllegalPsrClassPathInspection Phinx 根据迁移文件名查找全局类。
 */
final class CreateCans extends AbstractMigration
{
    public function up(): void
    {
        $this->table('cans', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'uuid', ['null' => false])
            ->addColumn('sea_id', 'smallinteger', ['null' => false])
            ->addColumn('author_user_id', 'uuid', ['null' => false])
            ->addColumn('content', 'text', ['null' => false])
            ->addColumn('visibility', 'string', ['limit' => 16, 'null' => false, 'default' => 'PUBLIC'])
            ->addColumn('allow_comment', 'boolean', ['default' => true, 'null' => false])
            ->addColumn('show_guardian', 'boolean', ['default' => false, 'null' => false])
            ->addColumn('reply_count', 'integer', ['default' => 0, 'null' => false])
            ->addColumn('like_count', 'integer', ['default' => 0, 'null' => false])
            ->addColumn('created_at', 'timestamp', ['timezone' => true, 'null' => false])
            ->addColumn('updated_at', 'timestamp', ['timezone' => true, 'null' => true])
            ->addForeignKey('sea_id', 'seas', 'id', [
                'delete' => 'RESTRICT',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_cans_sea_id',
            ])
            ->create();

        $this->execute("ALTER TABLE cans ADD CONSTRAINT ck_cans_visibility CHECK (visibility IN ('PUBLIC', 'PRIVATE', 'SHADOW_HIDDEN', 'DELETED'))");
        $this->execute('ALTER TABLE cans ADD CONSTRAINT ck_cans_counts_non_negative CHECK (reply_count >= 0 AND like_count >= 0)');

        // 海列表按 (created_at DESC, id DESC) keyset 翻页，Phinx 建表 API 不表达列序，单独创建
        $this->execute('CREATE INDEX idx_cans_sea_created ON cans (sea_id, created_at DESC, id DESC)');
    }

    public function down(): void
    {
        $this->table('cans')->drop()->save();
    }
}
