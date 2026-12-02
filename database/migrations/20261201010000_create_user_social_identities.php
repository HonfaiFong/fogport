<?php

use Phinx\Migration\AbstractMigration;

/**
 * Identity 模块：第三方登录身份绑定表。
 *
 * 设计要点：
 * - 账号内身份只认 Fogport 的 users.id（UUIDv7）；平台 AppID 由服务端配置选取，不信任客户端
 * - openid 是平台返回的稳定用户标识（不是凭据）；第三方 access_token 与原始响应一律不落库
 * - UNIQUE(provider, app_id, openid)：同一平台身份只能属于一个账号，不做自动合并
 * - UNIQUE(user_id, provider)：每个账号在单一平台最多绑定一个身份
 *
 * 本迁移只建表，不触碰 users.phone_hash：存量库可以先回填绑定，再由后续迁移解除手机号登录。
 *
 * @noinspection PhpIllegalPsrClassPathInspection Phinx 根据迁移文件名查找全局类。
 */
final class CreateUserSocialIdentities extends AbstractMigration
{
    public function change(): void
    {
        $table = $this->table('user_social_identities', [
            'id' => false,
            'primary_key' => 'id',
        ]);

        $table
            ->addColumn('id', 'uuid', ['null' => false])
            ->addColumn('user_id', 'uuid', ['null' => false])
            ->addColumn('provider', 'string', ['limit' => 16, 'null' => false, 'comment' => '登录平台：wechat / qq'])
            ->addColumn('app_id', 'string', ['limit' => 64, 'null' => false, 'comment' => '服务端校验所用的平台应用 AppID'])
            ->addColumn('openid', 'string', ['limit' => 64, 'null' => false, 'comment' => '平台返回的稳定用户标识'])
            ->addColumn('created_at', 'timestamp', ['timezone' => true, 'null' => false])
            ->addIndex(['provider', 'app_id', 'openid'], ['unique' => true, 'name' => 'uk_social_identities_provider_app_openid'])
            ->addIndex(['user_id', 'provider'], ['unique' => true, 'name' => 'uk_social_identities_user_provider'])
            // 同模块（Identity）内加物理外键；账号注销时随 users 行级联删除
            ->addForeignKey('user_id', 'users', 'id', [
                'delete' => 'CASCADE',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_social_identities_user_id',
            ])
            ->create();
    }
}
