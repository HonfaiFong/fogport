<?php

use Phinx\Migration\AbstractMigration;

/**
 * Identity 模块：推送设备绑定所属认证会话（user_push_devices.session_id）。
 *
 * 兼容存量行：session_id 为可空 UUID，升级前既有行置 NULL，仅在客户端通过有效会话
 * 重新上报绑定后才进入可投递列表；同模块外键指向 user_refresh_tokens(id)（ON DELETE SET NULL）。
 *
 * @noinspection PhpIllegalPsrClassPathInspection Phinx 根据迁移文件名查找全局类。
 */
final class ModifyUserPushDevicesAddSessionId extends AbstractMigration
{
    public function change(): void
    {
        $this->table('user_push_devices')
            ->addColumn('session_id', 'uuid', ['null' => true, 'after' => 'user_id'])
            ->addIndex(['session_id'], ['name' => 'idx_push_devices_session_id'])
            ->addForeignKey('session_id', 'user_refresh_tokens', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_push_devices_session_id',
            ])
            ->update();
    }
}
