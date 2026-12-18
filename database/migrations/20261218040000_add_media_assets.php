<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddMediaAssets extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
CREATE TABLE media_assets (
    id uuid PRIMARY KEY, owner_id uuid NOT NULL, client_upload_id uuid NOT NULL,
    purpose text NOT NULL CHECK (purpose IN ('CAN_IMAGE','CHAT_IMAGE','CHAT_VOICE','AVATAR')),
    state text NOT NULL CHECK (state IN ('UPLOADING','VERIFYING','READY','BOUND','REJECTED','DELETE_PENDING','DELETED')),
    mime text NOT NULL, size_bytes integer NOT NULL CHECK (size_bytes BETWEEN 1 AND 8388608),
    duration_ms integer, width integer, height integer, resource_id uuid, object_key text UNIQUE,
    expires_at timestamptz NOT NULL, lease_id uuid, lease_until timestamptz,
    UNIQUE(owner_id,client_upload_id),
    CHECK ((resource_id IS NOT NULL) = (state = 'BOUND')),
    CHECK (state NOT IN ('READY','BOUND') OR (object_key IS NOT NULL AND
      CASE WHEN purpose = 'CHAT_VOICE' THEN duration_ms IS NOT NULL AND duration_ms BETWEEN 1000 AND 60000
      ELSE width IS NOT NULL AND height IS NOT NULL AND width > 0 AND height > 0 END))
);
CREATE INDEX media_work ON media_assets(state, expires_at);
CREATE INDEX media_bound ON media_assets(resource_id) WHERE state='BOUND';
ALTER TABLE cans ADD media_items jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(media_items)='array' AND jsonb_array_length(media_items)<=1);
ALTER TABLE users ADD avatar_media_id uuid;
ALTER TABLE messages DROP CONSTRAINT ck_messages_recall_type, ADD CONSTRAINT ck_messages_recall_type CHECK (recalled_at IS NULL OR msg_type IN ('TEXT','IMAGE','VOICE'));
SQL);
    }

    public function down(): void
    {
        $this->execute("ALTER TABLE messages DROP CONSTRAINT ck_messages_recall_type, ADD CONSTRAINT ck_messages_recall_type CHECK (recalled_at IS NULL OR msg_type IN ('TEXT','IMAGE'))");
        $this->execute('ALTER TABLE users DROP avatar_media_id');
        $this->execute('ALTER TABLE cans DROP media_items');
        $this->execute('DROP TABLE media_assets');
    }
}
