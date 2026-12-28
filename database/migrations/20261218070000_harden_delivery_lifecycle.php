<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class HardenDeliveryLifecycle extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
ALTER TABLE users ADD purge_retry_at timestamptz, ADD purge_attempts integer NOT NULL DEFAULT 0;
ALTER TABLE account_deletions ADD retry_at timestamptz NOT NULL DEFAULT now(), ADD attempts integer NOT NULL DEFAULT 0;
CREATE INDEX deletion_due ON account_deletions(retry_at, user_id) WHERE completed_at IS NULL;
CREATE TABLE pending_pool_removals (can_id uuid PRIMARY KEY, sea_id smallint NOT NULL);
CREATE TABLE block_revisions (pair_key text PRIMARY KEY, revision uuid NOT NULL);
ALTER TABLE conversations ADD reopen_revision uuid;
ALTER TABLE flash_requests ADD check_at timestamptz NOT NULL DEFAULT now(), ADD block_revision uuid;
CREATE INDEX flash_due ON flash_requests(check_at, conversation_id) WHERE state='MATCHED';
CREATE INDEX flash_waiting_due ON flash_requests(check_at, id) WHERE state='WAITING';
CREATE INDEX flash_terminal ON flash_requests(created_at) WHERE state IN ('CANCELLED','EXPIRED','ENDED');
CREATE INDEX flash_waiting_expiry ON flash_requests(expires_at) WHERE state='WAITING';
ALTER TABLE media_assets ADD attempts integer NOT NULL DEFAULT 0, ADD failure_reason text;
CREATE TABLE media_cleanup (object_key text PRIMARY KEY, due_at timestamptz NOT NULL);
CREATE INDEX media_cleanup_due ON media_cleanup(due_at);
SQL);
    }

    public function down(): void
    {
        $this->execute(<<<'SQL'
DO $$
BEGIN
    IF EXISTS (SELECT FROM users WHERE purge_at IS NOT NULL)
       OR EXISTS (SELECT FROM account_deletions)
       OR EXISTS (SELECT FROM pending_pool_removals)
       OR EXISTS (SELECT FROM media_cleanup)
       OR EXISTS (SELECT FROM media_assets WHERE state <> 'DELETED')
       OR EXISTS (SELECT FROM flash_requests WHERE state IN ('WAITING','MATCHED'))
       OR EXISTS (SELECT FROM conversations WHERE reopen_requested_by IS NOT NULL)
    THEN RAISE EXCEPTION 'Active lifecycle data requires explicit reconciliation before downgrade';
    END IF;
END $$;
DROP TABLE pending_pool_removals, block_revisions, media_cleanup;
ALTER TABLE users DROP purge_retry_at, DROP purge_attempts;
ALTER TABLE account_deletions DROP retry_at, DROP attempts;
ALTER TABLE conversations DROP reopen_revision;
DROP INDEX flash_waiting_expiry, flash_terminal;
ALTER TABLE flash_requests DROP check_at, DROP block_revision;
ALTER TABLE media_assets DROP attempts, DROP failure_reason;
SQL);
    }
}
