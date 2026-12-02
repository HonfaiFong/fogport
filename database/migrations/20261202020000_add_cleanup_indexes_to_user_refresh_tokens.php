<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/** @noinspection PhpIllegalPsrClassPathInspection Phinx 根据迁移文件名查找全局类。 */
final class AddCleanupIndexesToUserRefreshTokens extends AbstractMigration
{
    public function up(): void
    {
        $this->execute('CREATE INDEX idx_refresh_tokens_expires_at ON user_refresh_tokens (expires_at)');
        $this->execute('CREATE INDEX idx_refresh_tokens_revoked_at ON user_refresh_tokens (revoked_at) WHERE revoked_at IS NOT NULL');
    }

    public function down(): void
    {
        $this->execute('DROP INDEX idx_refresh_tokens_revoked_at');
        $this->execute('DROP INDEX idx_refresh_tokens_expires_at');
    }
}
