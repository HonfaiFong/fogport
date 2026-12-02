<?php

use Phinx\Migration\AbstractMigration;

/**
 * Identity 模块：下线手机号登录，移除 users.phone_hash 及其唯一索引。
 *
 * 升级前置条件（存量库）：phone_hash 移除后手机号登录不复存在，任何没有第三方绑定的存量用户都将永久失去
 * 登录能力。因此本迁移在动表之前先做检查，发现以下任一情况立即中止且不做任何变更（PostgreSQL 上 Phinx
 * 以事务执行迁移）：
 *   1. 存在没有 user_social_identities 绑定的用户；
 *   2. 存在协议 / 隐私版本或接受时间缺失的用户。
 * 处理方式：先执行前两条迁移，为每个存量用户回填一条绑定与协议记录，再执行本迁移；
 * 若库内只有开发测试数据，确认后清空 users 即可。空库直接通过。
 *
 * 回滚只能尽力而为：新用户没有手机号，phone_hash 以可空列 + 唯一索引的形式恢复。
 *
 * @noinspection PhpIllegalPsrClassPathInspection Phinx 根据迁移文件名查找全局类。
 */
final class ModifyUsersRemovePhoneHash extends AbstractMigration
{
    /** @noinspection SqlNoDataSourceInspection 由 Phinx 的 PostgreSQL 连接执行。 */
    private const string BLOCKED_USERS_SQL =
        'SELECT COUNT(*) AS total FROM users u '
        . 'WHERE NOT EXISTS (SELECT 1 FROM user_social_identities i WHERE i.user_id = u.id) '
        . 'OR u.terms_version IS NULL OR u.privacy_version IS NULL OR u.terms_accepted_at IS NULL';

    public function up(): void
    {
        $row = $this->fetchRow(self::BLOCKED_USERS_SQL);
        if ((int) ($row['total'] ?? 0) > 0) {
            throw new RuntimeException(
                'users 中存在 ' . (int) $row['total'] . ' 个没有第三方绑定或缺少协议记录的存量用户，'
                . '移除 phone_hash 后他们将无法登录。请先回填 user_social_identities 与协议记录，或确认清空存量用户后再执行本迁移。'
            );
        }

        $this->table('users')
            ->changeColumn('terms_version', 'string', ['limit' => 32, 'null' => false, 'comment' => '注册时确认的用户协议版本'])
            ->changeColumn('privacy_version', 'string', ['limit' => 32, 'null' => false, 'comment' => '注册时确认的隐私政策版本'])
            ->changeColumn('terms_accepted_at', 'timestamp', ['timezone' => true, 'null' => false, 'comment' => '注册时确认协议与隐私政策的时间'])
            ->removeIndexByName('uk_users_phone_hash')
            ->removeColumn('phone_hash')
            ->update();
    }

    public function down(): void
    {
        $this->table('users')
            ->addColumn('phone_hash', 'string', ['limit' => 64, 'null' => true, 'comment' => '已废弃：手机号登录已下线，仅为回滚保留'])
            ->addIndex(['phone_hash'], ['unique' => true, 'name' => 'uk_users_phone_hash'])
            ->changeColumn('terms_version', 'string', ['limit' => 32, 'null' => true, 'comment' => '注册时确认的用户协议版本'])
            ->changeColumn('privacy_version', 'string', ['limit' => 32, 'null' => true, 'comment' => '注册时确认的隐私政策版本'])
            ->changeColumn('terms_accepted_at', 'timestamp', ['timezone' => true, 'null' => true, 'comment' => '注册时确认协议与隐私政策的时间'])
            ->update();
    }
}
