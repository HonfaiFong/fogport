<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Can 模块（M7 个人中心）：跨海本人发布、本人评论与本人共鸣倒序分页索引。
 *
 * 既有索引 idx_cans_sea_created / idx_comments_can_created / can_likes PK 分别以
 * sea_id / can_id 为前导列，无法直接支持按本人跨海倒序 keyset 翻页。
 * 本迁移仅新增三张表的用户维度联合索引，down() 仅删除本次新增索引；
 * 已有大表上线前需评估建索引写阻塞，按部署窗口执行。
 *
 * @noinspection PhpIllegalPsrClassPathInspection Phinx 根据迁移文件名查找全局类。
 */
final class AddPersonalCenterIndexes extends AbstractMigration
{
    public function up(): void
    {
        $this->execute('CREATE INDEX idx_cans_author_created ON cans (author_user_id, created_at DESC, id DESC)');
        $this->execute('CREATE INDEX idx_comments_author_created ON comments (author_user_id, created_at DESC, id DESC)');
        $this->execute('CREATE INDEX idx_can_likes_user_created ON can_likes (user_id, created_at DESC, can_id DESC)');
    }

    public function down(): void
    {
        $this->execute('DROP INDEX IF EXISTS idx_can_likes_user_created');
        $this->execute('DROP INDEX IF EXISTS idx_comments_author_created');
        $this->execute('DROP INDEX IF EXISTS idx_cans_author_created');
    }
}
