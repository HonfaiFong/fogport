<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddConversationClosure extends AbstractMigration
{
    public function up(): void
    {
        $this->execute('ALTER TABLE conversations ADD closed_at timestamptz, ADD close_version bigint NOT NULL DEFAULT 0, ADD reopen_requested_by uuid');
    }

    public function down(): void
    {
        $this->execute('ALTER TABLE conversations DROP closed_at, DROP close_version, DROP reopen_requested_by');
    }
}
