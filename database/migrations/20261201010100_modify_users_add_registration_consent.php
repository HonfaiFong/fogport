<?php

use Phinx\Migration\AbstractMigration;

/**
 * Identity 模块：users 记录注册时确认的协议与隐私政策版本。
 *
 * 三列先以可空加入，给存量库留出回填窗口（存量用户必须补齐绑定与协议记录后才能通过下一条迁移）；
 * 20261201010200 在确认没有缺漏后统一收紧为 NOT NULL，并移除 phone_hash。
 * 这里刻意不给默认值：默认值会伪造从未发生过的「用户已同意」。
 *
 * @noinspection PhpIllegalPsrClassPathInspection Phinx 根据迁移文件名查找全局类。
 */
final class ModifyUsersAddRegistrationConsent extends AbstractMigration
{
    public function change(): void
    {
        $this->table('users')
            ->addColumn('terms_version', 'string', ['limit' => 32, 'null' => true, 'comment' => '注册时确认的用户协议版本'])
            ->addColumn('privacy_version', 'string', ['limit' => 32, 'null' => true, 'comment' => '注册时确认的隐私政策版本'])
            ->addColumn('terms_accepted_at', 'timestamp', ['timezone' => true, 'null' => true, 'comment' => '注册时确认协议与隐私政策的时间'])
            ->update();
    }
}
