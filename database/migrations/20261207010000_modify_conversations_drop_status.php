<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * 删除 conversations.status 镜像列（重复状态收敛）。
 *
 * 背景：授权（发送 / 建聊 / 列表过滤 / 亮相）一律直查 Safety 的双向拉黑 PG 真值，
 * status 只由拉黑联动监听器同步维护，是纯镜像：无任何读取点，且与真值存在
 * 提交后窗口期的天然滞后。改为「无本地派生状态」后删除该列与 CHECK 约束。
 *
 * 部署顺序（compose.prod.yaml 的迁移一次性服务按此保证）：
 * 1. 先发布不再写入 status 的新版本代码（本仓库起即不再读写该列，兼容旧 schema）；
 * 2. 所有旧 Worker 停止写入后，再执行本迁移删除列；
 * 3. 回退旧版本代码前必须先 `php webman migrate:rollback` 恢复列（down() 以
 *    DEFAULT 'ACTIVE' 补回，不回填 CLOSED_BY_BLOCK——旧代码授权同样直查真值，
 *    仅监听器在下一个拉黑/解除事件时收敛该镜像，回退期间无行为差异）。
 *
 * @noinspection PhpIllegalPsrClassPathInspection Phinx 根据迁移文件名查找全局类。
 */
final class ModifyConversationsDropStatus extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->table('conversations')->hasColumn('status')) {
            return;
        }
        $this->execute('ALTER TABLE conversations DROP CONSTRAINT IF EXISTS ck_conversations_status');
        $this->execute('ALTER TABLE conversations DROP COLUMN status');
    }

    public function down(): void
    {
        if ($this->table('conversations')->hasColumn('status')) {
            return;
        }
        // 旧 schema 的原始定义：varchar(16) NOT NULL DEFAULT 'ACTIVE' + CHECK
        $this->execute("ALTER TABLE conversations ADD COLUMN status varchar(16) NOT NULL DEFAULT 'ACTIVE'");
        $this->execute("ALTER TABLE conversations ADD CONSTRAINT ck_conversations_status CHECK (status IN ('ACTIVE', 'CLOSED_BY_BLOCK'))");
    }
}
