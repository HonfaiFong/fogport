<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddAnnouncements extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
CREATE TABLE announcements (
    id uuid PRIMARY KEY, title varchar(100) NOT NULL, content varchar(4000) NOT NULL,
    published_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at timestamptz NOT NULL CHECK (expires_at > published_at)
);
CREATE INDEX announcement_expiry ON announcements(expires_at);
CREATE TABLE announcement_reads (
    announcement_id uuid NOT NULL REFERENCES announcements(id) ON DELETE CASCADE,
    user_id uuid NOT NULL, read_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id,announcement_id)
);
SQL);
    }

    public function down(): void
    {
        $this->execute('DROP TABLE announcement_reads, announcements');
    }
}
