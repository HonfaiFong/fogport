<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Chat 模块（M10 私聊增强）：会话成员的本人维度置顶 / 归档与消息撤回。
 *
 * 设计要点：
 * - conversation_members 新增可空 pinned_at / archived_at（本人偏好，互斥 CHECK）：
 *   旧数据默认全 NULL（普通会话）；设置变更绝不写 conversations 的 last_msg_at / last_msg_preview；
 * - 部分索引 idx_conversation_members_user_pinned 只覆盖置顶行，服务置顶列表的
 *   (pinned_at DESC, conversation_id DESC) keyset 扫描（本人成员域驱动）；
 * - messages 新增可空 recalled_at / recall_seq（成对，非空时 recall_seq > seq）；
 *   仅 TEXT / IMAGE 允许撤回（TEXT 为当前实现，IMAGE 为 M9 前向兼容白名单）；
 * - ck_messages_msg_type 扩展 SYSTEM_RECALL 控制消息；ck_messages_client_msg_required
 *   语义精确化：TEXT / IMAGE / VOICE 必带 client_msg_id，SYSTEM_REVEAL 与 SYSTEM_RECALL
 *   必须 client_msg_id IS NULL；既有复合外键与两条唯一约束保持不变；
 * - down() 仅在无撤回数据（无 SYSTEM_RECALL 行、无已标记消息）时可执行：存量撤回数据
 *   会被恢复的旧 CHECK 拒绝并整体回滚——回退须先关闭撤回写入，禁止带数据强行降级。
 *
 * @noinspection PhpIllegalPsrClassPathInspection Phinx 根据迁移文件名查找全局类。
 */
final class AddChatMemberPreferencesAndRecall extends AbstractMigration
{
    public function up(): void
    {
        $this->table('conversation_members')
            ->addColumn('pinned_at', 'timestamp', ['timezone' => true, 'null' => true])
            ->addColumn('archived_at', 'timestamp', ['timezone' => true, 'null' => true])
            ->save();
        // 置顶与归档互斥：归档时清 pinned_at（反向同理），约束只作不变式兜底
        $this->execute('ALTER TABLE conversation_members ADD CONSTRAINT ck_conversation_members_pin_archive_mutex CHECK (NOT (pinned_at IS NOT NULL AND archived_at IS NOT NULL))');
        $this->execute('CREATE INDEX idx_conversation_members_user_pinned ON conversation_members (user_id, pinned_at DESC, conversation_id DESC) WHERE pinned_at IS NOT NULL');

        $this->table('messages')
            ->addColumn('recalled_at', 'timestamp', ['timezone' => true, 'null' => true])
            ->addColumn('recall_seq', 'biginteger', ['null' => true])
            ->save();
        $this->execute("ALTER TABLE messages DROP CONSTRAINT ck_messages_msg_type, ADD CONSTRAINT ck_messages_msg_type CHECK (msg_type IN ('TEXT', 'IMAGE', 'VOICE', 'SYSTEM_REVEAL', 'SYSTEM_RECALL'))");
        // 撤回只作用于客户端图文消息；SYSTEM_* 控制消息不可撤回
        $this->execute("ALTER TABLE messages ADD CONSTRAINT ck_messages_recall_type CHECK (recalled_at IS NULL OR msg_type IN ('TEXT', 'IMAGE'))");
        $this->execute('ALTER TABLE messages ADD CONSTRAINT ck_messages_recall_pair CHECK ((recalled_at IS NULL AND recall_seq IS NULL) OR (recalled_at IS NOT NULL AND recall_seq IS NOT NULL AND recall_seq > seq))');
        // 幂等键语义精确化：客户端消息必带，系统控制消息必不带
        $this->execute("ALTER TABLE messages DROP CONSTRAINT ck_messages_client_msg_required, ADD CONSTRAINT ck_messages_client_msg_required CHECK ((msg_type IN ('TEXT', 'IMAGE', 'VOICE') AND client_msg_id IS NOT NULL) OR (msg_type IN ('SYSTEM_REVEAL', 'SYSTEM_RECALL') AND client_msg_id IS NULL))");
    }

    public function down(): void
    {
        $this->execute('ALTER TABLE messages DROP CONSTRAINT ck_messages_recall_pair, DROP CONSTRAINT ck_messages_recall_type');
        $this->execute("ALTER TABLE messages DROP CONSTRAINT ck_messages_msg_type, ADD CONSTRAINT ck_messages_msg_type CHECK (msg_type IN ('TEXT', 'IMAGE', 'VOICE', 'SYSTEM_REVEAL'))");
        $this->execute("ALTER TABLE messages DROP CONSTRAINT ck_messages_client_msg_required, ADD CONSTRAINT ck_messages_client_msg_required CHECK (msg_type = 'SYSTEM_REVEAL' OR client_msg_id IS NOT NULL)");
        $this->execute('DROP INDEX IF EXISTS idx_conversation_members_user_pinned');
        $this->execute('ALTER TABLE conversation_members DROP CONSTRAINT ck_conversation_members_pin_archive_mutex');
        $this->table('messages')
            ->removeColumn('recalled_at')
            ->removeColumn('recall_seq')
            ->save();
        $this->table('conversation_members')
            ->removeColumn('pinned_at')
            ->removeColumn('archived_at')
            ->save();
    }
}
