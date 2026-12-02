<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * 跨注销保留的身份封禁标记。source_user_id 只供审计及按账号解封。
 *
 * @noinspection PhpIllegalPsrClassPathInspection Phinx 根据迁移文件名查找全局类。
 */
final class CreateBannedIdentityMarkers extends AbstractMigration
{
    public function up(): void
    {
        $this->table('banned_identity_markers', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'uuid', ['null' => false])
            ->addColumn('identity_type', 'string', ['limit' => 16, 'null' => false])
            ->addColumn('identity_hash', 'char', ['limit' => 64, 'null' => false])
            ->addColumn('source_user_id', 'uuid', ['null' => true])
            ->addColumn('reason', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('expires_at', 'timestamp', ['timezone' => true, 'null' => true])
            ->addColumn('lifted_at', 'timestamp', ['timezone' => true, 'null' => true])
            ->addColumn('created_at', 'timestamp', ['timezone' => true, 'null' => false])
            ->addIndex(['source_user_id'], ['name' => 'idx_banned_markers_source_user'])
            ->create();

        $this->execute('CREATE UNIQUE INDEX uk_banned_markers_active ON banned_identity_markers (identity_type, identity_hash) WHERE lifted_at IS NULL');
        $this->execute('CREATE INDEX idx_banned_markers_expires ON banned_identity_markers (expires_at) WHERE lifted_at IS NULL AND expires_at IS NOT NULL');
    }

    public function down(): void
    {
        $this->table('banned_identity_markers')->drop()->save();
    }
}
