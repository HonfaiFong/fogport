<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddAccountGracePeriod extends AbstractMigration
{
    public function up(): void
    {
        $this->execute('ALTER TABLE users ADD purge_at timestamptz');
        $this->execute('CREATE INDEX users_due ON users (purge_at) WHERE purge_at IS NOT NULL');
        $this->execute('CREATE TABLE account_deletions (user_id uuid PRIMARY KEY, completed_at timestamptz)');
        $this->execute('CREATE INDEX account_deletions_pending ON account_deletions (user_id) WHERE completed_at IS NULL');
    }

    public function down(): void
    {
        $this->execute('DROP TABLE account_deletions');
        $this->execute('ALTER TABLE users DROP COLUMN purge_at');
    }
}
