<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Chat 模块：会话、成员与消息。
 *
 * 设计要点：
 * - conversations.id 为应用层 UUIDv7；source_type/source_id 是指向 Can（罐头 / 评论）的
 *   跨模块逻辑标识（零外键），来源后续隐藏 / 删除不影响已建会话；
 * - pair_key 唯一：来源类型 + 来源 ID + 排序后的真实双方，同一来源同一对用户幂等复用；
 * - last_seq 从 0 开始，末条预览与时间随消息写入同事务推进（创建时刻即视为最近活动）；
 * - conversation_members 复合主键 (conversation_id, user_id)，REAL 成员创建即
 *   identity_revealed=true（从创建起可见，无系统亮相消息），PERSONA 成员初始脱敏；
 * - messages.seq 单调递增，UNIQUE(conversation_id, seq) 与
 *   UNIQUE(conversation_id, sender_user_id, client_msg_id) 分别兜底序号与幂等重放；
 *   发送者必须是会话成员：(conversation_id, sender_user_id) 复合外键指向成员表（同模块），
 *   该外键已间接约束会话存在，不再保留 messages → conversations 的重复直接外键；
 *   客户端消息（TEXT/IMAGE/VOICE）必须携带幂等键，body 必须是 JSON 对象；
 * - 会话成员 persona_id 是指向 Identity 的跨模块逻辑标识（零外键）。
 *
 * @noinspection PhpIllegalPsrClassPathInspection Phinx 根据迁移文件名查找全局类。
 */
final class CreateConversations extends AbstractMigration
{
    public function up(): void
    {
        $this->table('conversations', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'uuid', ['null' => false])
            ->addColumn('source_type', 'string', ['null' => false, 'limit' => 16])
            ->addColumn('source_id', 'uuid', ['null' => false])
            ->addColumn('pair_key', 'string', ['null' => false, 'limit' => 128])
            ->addColumn('last_seq', 'biginteger', ['null' => false, 'default' => 0])
            ->addColumn('last_msg_preview', 'text', ['null' => true])
            ->addColumn('last_msg_at', 'timestamp', ['timezone' => true, 'null' => false])
            ->addColumn('status', 'string', ['null' => false, 'limit' => 16, 'default' => 'ACTIVE'])
            ->addColumn('created_at', 'timestamp', ['timezone' => true, 'null' => false])
            ->addIndex(['pair_key'], ['unique' => true, 'name' => 'uk_conversations_pair_key'])
            ->create();

        $this->execute("ALTER TABLE conversations ADD CONSTRAINT ck_conversations_source_type CHECK (source_type IN ('CAN', 'COMMENT', 'FLASH_MATCH', 'PROFILE'))");
        $this->execute("ALTER TABLE conversations ADD CONSTRAINT ck_conversations_status CHECK (status IN ('ACTIVE', 'CLOSED_BY_BLOCK'))");
        $this->execute('ALTER TABLE conversations ADD CONSTRAINT ck_conversations_last_seq_non_negative CHECK (last_seq >= 0)');

        $this->table('conversation_members', ['id' => false, 'primary_key' => ['conversation_id', 'user_id']])
            ->addColumn('conversation_id', 'uuid', ['null' => false])
            ->addColumn('user_id', 'uuid', ['null' => false])
            ->addColumn('initial_mode', 'string', ['null' => false, 'limit' => 16])
            ->addColumn('persona_id', 'uuid', ['null' => true])
            ->addColumn('identity_revealed', 'boolean', ['null' => false, 'default' => false])
            ->addColumn('revealed_at', 'timestamp', ['timezone' => true, 'null' => true])
            ->addColumn('last_read_seq', 'biginteger', ['null' => false, 'default' => 0])
            ->addForeignKey('conversation_id', 'conversations', 'id', [
                'delete' => 'RESTRICT',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_conversation_members_conversation_id',
            ])
            ->create();

        $this->execute("ALTER TABLE conversation_members ADD CONSTRAINT ck_conversation_members_initial_mode CHECK (initial_mode IN ('REAL', 'PERSONA'))");
        $this->execute("ALTER TABLE conversation_members ADD CONSTRAINT ck_conversation_members_persona CHECK ((initial_mode = 'REAL' AND persona_id IS NULL) OR (initial_mode = 'PERSONA' AND persona_id IS NOT NULL))");
        // 真身成员从创建起对端可见：REAL 不允许存成未亮相（亮相动作只属于 PERSONA 成员）
        $this->execute("ALTER TABLE conversation_members ADD CONSTRAINT ck_conversation_members_real_revealed CHECK (initial_mode = 'PERSONA' OR identity_revealed)");
        $this->execute('ALTER TABLE conversation_members ADD CONSTRAINT ck_conversation_members_last_read_non_negative CHECK (last_read_seq >= 0)');
        // 会话列表 / 拉黑联动按 user_id 定位成员行：方案用 (user_id, conversation_id) 组合索引
        $this->execute('CREATE INDEX idx_conversation_members_user_conversation ON conversation_members (user_id, conversation_id)');

        $this->table('messages', ['id' => false, 'primary_key' => 'id'])
            ->addColumn('id', 'uuid', ['null' => false])
            ->addColumn('conversation_id', 'uuid', ['null' => false])
            ->addColumn('seq', 'biginteger', ['null' => false])
            ->addColumn('sender_user_id', 'uuid', ['null' => false])
            ->addColumn('msg_type', 'string', ['null' => false, 'limit' => 16])
            ->addColumn('body', 'jsonb', ['null' => false])
            ->addColumn('client_msg_id', 'string', ['null' => true, 'limit' => 64])
            ->addColumn('created_at', 'timestamp', ['timezone' => true, 'null' => false])
            ->addIndex(['conversation_id', 'seq'], ['unique' => true, 'name' => 'uk_messages_conversation_seq'])
            ->addIndex(['conversation_id', 'sender_user_id', 'client_msg_id'], ['unique' => true, 'name' => 'uk_messages_client_msg_id'])
            ->create();

        // 消息发送者必须属于该会话（同模块复合外键）；SYSTEM_REVEAL 的发送者是亮相者本人。
        // 该复合外键已间接约束 conversation_id 指向真实会话，不保留指向 conversations 的重复直接外键。
        $this->table('messages')
            ->addForeignKey(['conversation_id', 'sender_user_id'], 'conversation_members', ['conversation_id', 'user_id'], [
                'delete' => 'RESTRICT',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_messages_sender_is_member',
            ])
            ->save();

        $this->execute("ALTER TABLE messages ADD CONSTRAINT ck_messages_msg_type CHECK (msg_type IN ('TEXT', 'IMAGE', 'VOICE', 'SYSTEM_REVEAL'))");
        $this->execute('ALTER TABLE messages ADD CONSTRAINT ck_messages_seq_positive CHECK (seq >= 1)');
        // 客户端消息必须携带幂等键（系统消息除外）；消息体必须是 JSON 对象
        $this->execute("ALTER TABLE messages ADD CONSTRAINT ck_messages_client_msg_required CHECK (msg_type = 'SYSTEM_REVEAL' OR client_msg_id IS NOT NULL)");
        $this->execute("ALTER TABLE messages ADD CONSTRAINT ck_messages_body_object CHECK (jsonb_typeof(body) = 'object')");
    }

    public function down(): void
    {
        $this->table('messages')->drop()->save();
        $this->table('conversation_members')->drop()->save();
        $this->table('conversations')->drop()->save();
    }
}
