<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Notification 模块：站内互动通知表（notifications）。
 *
 * 设计要点：
 * - id 为应用层 UUIDv7；user_id 是指向 Identity users 的跨模块逻辑标识（零外键）；
 * - type 仅允许站内互动三种类型（CAN_COMMENTED / COMMENT_REPLIED / CAN_LIKED）；
 * - dedupe_key 仅内部使用，(user_id, dedupe_key) 唯一约束支撑单条原子 insertOrIgnore 幂等落库；
 * - payload 为 JSONB 对象，仅保存白名单来源标识（can_id 及按需 comment_id / reply_to_id / actor_id），
 *   不保存身份展示快照或用户正文；
 * - 列表索引 (user_id, created_at DESC, id DESC) 支撑 keyset 翻页；
 * - 未读部分索引 (user_id, type) WHERE is_read = false 支撑未读数分组统计与条件已读更新。
 *
 * @noinspection PhpIllegalPsrClassPathInspection Phinx 根据迁移文件名查找全局类。
 */
final class CreateNotifications extends AbstractMigration
{
    public function up(): void
    {
        $this->table('notifications', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'uuid', ['null' => false])
            ->addColumn('user_id', 'uuid', ['null' => false])
            ->addColumn('type', 'string', ['null' => false, 'limit' => 32])
            ->addColumn('dedupe_key', 'string', ['null' => false, 'limit' => 128])
            ->addColumn('payload', 'jsonb', ['null' => false])
            ->addColumn('is_read', 'boolean', ['null' => false, 'default' => false])
            ->addColumn('created_at', 'timestamp', ['timezone' => true, 'null' => false])
            ->addIndex(['user_id', 'dedupe_key'], ['unique' => true, 'name' => 'uk_notifications_user_dedupe'])
            ->create();

        $this->execute("ALTER TABLE notifications ADD CONSTRAINT ck_notifications_type CHECK (type IN ('CAN_COMMENTED', 'COMMENT_REPLIED', 'CAN_LIKED'))");
        $this->execute("ALTER TABLE notifications ADD CONSTRAINT ck_notifications_dedupe_key_non_empty CHECK (dedupe_key <> '')");
        $this->execute("ALTER TABLE notifications ADD CONSTRAINT ck_notifications_payload_object CHECK (jsonb_typeof(payload) = 'object')");

        $this->execute('CREATE INDEX idx_notifications_user_created ON notifications (user_id, created_at DESC, id DESC)');
        $this->execute('CREATE INDEX idx_notifications_user_unread_type ON notifications (user_id, type) WHERE is_read = false');
    }

    public function down(): void
    {
        $this->table('notifications')->drop()->save();
    }
}
