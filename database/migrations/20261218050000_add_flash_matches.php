<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddFlashMatches extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
CREATE TABLE flash_requests (
    id uuid PRIMARY KEY, user_id uuid NOT NULL, client_request_id uuid NOT NULL,
    sid uuid NOT NULL, socket_id text NOT NULL, tag text NOT NULL,
    state text NOT NULL CHECK (state IN ('WAITING','MATCHED','CANCELLED','EXPIRED','ENDED')),
    conversation_id uuid, created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    expires_at timestamptz NOT NULL DEFAULT clock_timestamp() + interval '30 seconds',
    disconnect_at timestamptz, UNIQUE(user_id,client_request_id),
    CHECK ((state='MATCHED') = (conversation_id IS NOT NULL))
);
CREATE UNIQUE INDEX flash_one ON flash_requests(user_id) WHERE state IN ('WAITING','MATCHED');
CREATE INDEX flash_by_tag ON flash_requests(tag,created_at) WHERE state='WAITING';
CREATE INDEX flash_conversation ON flash_requests(conversation_id) WHERE state='MATCHED';
SQL);
    }

    public function down(): void
    {
        $this->execute("DO $$ BEGIN IF EXISTS (SELECT 1 FROM flash_requests WHERE state='MATCHED') THEN RAISE EXCEPTION 'active flash sessions'; END IF; END $$");
        $this->execute('DROP TABLE flash_requests');
    }
}
