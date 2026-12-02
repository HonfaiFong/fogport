<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Can 模块：单帖身份（同一用户在同一罐头下的稳定匿名标识）。
 *
 * 设计要点：
 * - PK (can_id, user_id)：同一用户在同一罐头下只有一条身份记录，首次发言写入；
 *   不持久化楼主标记——楼主由 (cans.author_user_id, participants.user_id) 匹配推导
 * - scoped_token = substr(hmac_sha256(SCOPED_TOKEN_SECRET, can_id:user_id), 0, 16)，
 *   (can_id, scoped_token) 唯一约束兜底哈希截断碰撞；同帖稳定，跨帖不同
 * - identity_mode 与 persona_id 互斥 CHECK：REAL 时 persona_id 必为 NULL，PERSONA 时必填
 * - can_id 同模块外键指向 cans；user_id / persona_id 是指向 Identity 的跨模块逻辑标识，零外键，
 *   账号注销级联清分身后历史内容经 Identity Facade 渲染为「已注销用户」
 *
 * @noinspection PhpIllegalPsrClassPathInspection Phinx 根据迁移文件名查找全局类。
 */
final class CreateCanParticipants extends AbstractMigration
{
    public function up(): void
    {
        $this->table('can_participants', ['id' => false, 'primary_key' => ['can_id', 'user_id']])
            ->addColumn('can_id', 'uuid', ['null' => false])
            ->addColumn('user_id', 'uuid', ['null' => false])
            ->addColumn('scoped_token', 'string', ['limit' => 16, 'null' => false])
            ->addColumn('identity_mode', 'string', ['limit' => 8, 'null' => false])
            ->addColumn('persona_id', 'uuid', ['null' => true])
            ->addIndex(['can_id', 'scoped_token'], ['unique' => true, 'name' => 'uk_can_participants_scoped_token'])
            ->addForeignKey('can_id', 'cans', 'id', [
                'delete' => 'RESTRICT',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_can_participants_can_id',
            ])
            ->create();

        $this->execute("ALTER TABLE can_participants ADD CONSTRAINT ck_can_participants_identity CHECK ("
            . "identity_mode IN ('REAL', 'PERSONA') AND ("
            . "(identity_mode = 'REAL' AND persona_id IS NULL) OR "
            . "(identity_mode = 'PERSONA' AND persona_id IS NOT NULL)))");
    }

    public function down(): void
    {
        $this->table('can_participants')->drop()->save();
    }
}
