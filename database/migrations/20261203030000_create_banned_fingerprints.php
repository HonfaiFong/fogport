<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * 跨注销保留的设备指纹封禁（Safety 侧）。value_hash 只存 HMAC-SHA256 归档，
 * 原始设备标识不落库；source_user_id 仅供审计及按账号解封。
 * 生效语义与 banned_identity_markers 一致：未解封且未过期；重复登记保留永久或最晚截止时间。
 *
 * @noinspection PhpIllegalPsrClassPathInspection Phinx 根据迁移文件名查找全局类。
 */
final class CreateBannedFingerprints extends AbstractMigration
{
    public function up(): void
    {
        $this->table('banned_fingerprints', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'uuid', ['null' => false])
            ->addColumn('type', 'string', ['limit' => 16, 'null' => false])
            ->addColumn('value_hash', 'char', ['limit' => 64, 'null' => false])
            ->addColumn('source_user_id', 'uuid', ['null' => true])
            ->addColumn('reason', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('expires_at', 'timestamp', ['timezone' => true, 'null' => true])
            ->addColumn('lifted_at', 'timestamp', ['timezone' => true, 'null' => true])
            ->addColumn('created_at', 'timestamp', ['timezone' => true, 'null' => false])
            ->addIndex(['source_user_id'], ['name' => 'idx_banned_fingerprints_source_user'])
            ->create();

        $this->execute('CREATE UNIQUE INDEX uk_banned_fingerprints_active ON banned_fingerprints (type, value_hash) WHERE lifted_at IS NULL');
        $this->execute('CREATE INDEX idx_banned_fingerprints_expires ON banned_fingerprints (expires_at) WHERE lifted_at IS NULL AND expires_at IS NOT NULL');
    }

    public function down(): void
    {
        $this->table('banned_fingerprints')->drop()->save();
    }
}
