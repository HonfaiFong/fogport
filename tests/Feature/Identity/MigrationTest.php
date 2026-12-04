<?php

namespace tests\Feature\Identity;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use tests\Support\IdentityTestApp;

/**
 * Identity 相关迁移在真实 PostgreSQL 上的行为：空库实施、回滚、存量库的升级前置条件。
 */
final class MigrationTest extends IdentityTestCase
{
    private const string LEGACY_USER = '019a0000-0000-7000-8000-000000000001';

    /** 协议列加入之后、移除 phone_hash 之前的版本 */
    private const int MIGRATION_CONSENT = 20261201010100;

    protected function setUp(): void
    {
        // 上一条用例可能把库留在旧版本并留有存量用户，先整体重置
        IdentityTestApp::boot();
        self::resetSchema();
        parent::setUp();
    }

    public function testFreshDatabaseMigratesToIdentitySchema(): void
    {
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());
        // 手机号登录已下线
        $this->assertSame(0, self::columnCount('users', 'phone_hash'));
        $this->assertSame(0, self::indexCount('uk_users_phone_hash'));
        // 注册协议记录必须有值
        foreach (['terms_version', 'privacy_version', 'terms_accepted_at'] as $column) {
            $this->assertSame('NO', self::nullable('users', $column), "users.$column 应为 NOT NULL");
        }
        // 第三方身份绑定表：两个唯一约束 + 级联外键
        $this->assertSame('NO', self::nullable('user_social_identities', 'openid'));
        $this->assertSame(1, self::indexCount('uk_social_identities_provider_app_openid'));
        $this->assertSame(1, self::indexCount('uk_social_identities_user_provider'));
        /** @noinspection SqlNoDataSourceInspection 由隔离的 PostgreSQL 集成测试执行。 */
        $cascade = DB::selectOne("SELECT confdeltype AS type FROM pg_constraint WHERE conname = 'fk_social_identities_user_id'");
        $this->assertSame('c', $cascade->type, '外键应为 ON DELETE CASCADE');
    }

    public function testBannedMarkerTableHasExpectedTypesPartialIndexesAndNoForeignKey(): void
    {
        $columns = DB::table('information_schema.columns')->where('table_schema', 'public')
            ->where('table_name', 'banned_identity_markers')->get()->keyBy('column_name');
        $expected = [
            'id' => ['uuid', 'NO', null],
            'identity_type' => ['character varying', 'NO', 16],
            'identity_hash' => ['character', 'NO', 64],
            'source_user_id' => ['uuid', 'YES', null],
            'reason' => ['character varying', 'NO', 255],
            'expires_at' => ['timestamp with time zone', 'YES', null],
            'lifted_at' => ['timestamp with time zone', 'YES', null],
            'created_at' => ['timestamp with time zone', 'NO', null],
        ];
        $this->assertCount(count($expected), $columns);
        foreach ($expected as $name => $definition) {
            $column = $columns[$name];
            $this->assertSame($definition, [$column->data_type, $column->is_nullable, $column->character_maximum_length]);
        }
        $constraints = DB::table('information_schema.table_constraints')->where('table_schema', 'public')
            ->where('table_name', 'banned_identity_markers');
        $this->assertSame(0, (clone $constraints)->where('constraint_type', 'FOREIGN KEY')->count());
        $indexes = DB::table('pg_indexes')->where('schemaname', 'public')->where('tablename', 'banned_identity_markers')
            ->pluck('indexdef', 'indexname');
        $this->assertStringContainsString('UNIQUE INDEX', $indexes['banned_identity_markers_pkey']);
        $this->assertStringContainsString('(id)', $indexes['banned_identity_markers_pkey']);
        $this->assertStringContainsString('UNIQUE INDEX', $indexes['uk_banned_markers_active']);
        $this->assertStringContainsString('(identity_type, identity_hash) WHERE (lifted_at IS NULL)', $indexes['uk_banned_markers_active']);
        $this->assertStringContainsString('(source_user_id)', $indexes['idx_banned_markers_source_user']);
        $this->assertStringContainsString('(expires_at) WHERE ((lifted_at IS NULL) AND (expires_at IS NOT NULL))', $indexes['idx_banned_markers_expires']);

        self::rollbackTo(20261201010200);
        $this->assertSame(0, self::columnCount('banned_identity_markers', 'id'));
        foreach ($indexes->keys() as $index) {
            $this->assertSame(0, self::indexCount($index));
        }
        $this->assertSame(1, self::socialIdentitiesTableCount());
        self::migrate();
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());
    }

    public function testSessionCleanupIndexesAreCreatedAndRolledBack(): void
    {
        $indexes = DB::table('pg_indexes')->where('schemaname', 'public')->where('tablename', 'user_refresh_tokens')
            ->pluck('indexdef', 'indexname');
        $this->assertStringEndsWith('USING btree (expires_at)', $indexes['idx_refresh_tokens_expires_at']);
        $this->assertStringEndsWith('USING btree (revoked_at) WHERE (revoked_at IS NOT NULL)', $indexes['idx_refresh_tokens_revoked_at']);

        self::rollbackTo(20261202010000);
        $this->assertSame(0, self::indexCount('idx_refresh_tokens_expires_at'));
        $this->assertSame(0, self::indexCount('idx_refresh_tokens_revoked_at'));
        $this->assertSame(1, self::indexCount('uk_refresh_tokens_hash'));
        self::migrate();
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());
    }

    public function testPushDeviceSessionIdMigrationUpgradeAndRollback(): void
    {
        self::rollbackTo(20261207010000);
        $this->assertSame(0, self::columnCount('user_push_devices', 'session_id'));
        $this->assertSame(0, self::indexCount('idx_push_devices_session_id'));

        $legacyUserId = '019a0000-0000-7000-8000-000000000002';
        $legacyDeviceId = '019a0000-0000-7000-8000-000000000003';
        DB::table('users')->insert([
            'id' => $legacyUserId,
            'nickname' => 'legacy-push',
            'terms_version' => '1.0',
            'privacy_version' => '1.0',
            'terms_accepted_at' => '2026-12-01 00:00:00+00',
            'created_at' => '2026-12-01 00:00:00+00',
        ]);
        DB::table('user_push_devices')->insert([
            'id' => $legacyDeviceId,
            'user_id' => $legacyUserId,
            'platform' => 'ios',
            'vendor' => 'apns',
            'push_token' => 'legacy-push-token',
            'device_id' => 'legacy-handset',
            'updated_at' => '2026-12-01 00:00:00+00',
        ]);

        self::migrate();
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());
        $column = DB::table('information_schema.columns')
            ->where('table_schema', 'public')
            ->where('table_name', 'user_push_devices')
            ->where('column_name', 'session_id')
            ->first();
        $this->assertNotNull($column);
        $this->assertSame('uuid', $column->data_type);
        $this->assertSame('YES', $column->is_nullable);
        $this->assertSame(1, self::indexCount('idx_push_devices_session_id'));
        /** @noinspection SqlNoDataSourceInspection 由隔离的 PostgreSQL 集成测试执行。 */
        $fk = DB::selectOne("SELECT confdeltype AS type FROM pg_constraint WHERE conname = 'fk_push_devices_session_id'");
        $this->assertNotNull($fk);
        $this->assertSame('c', $fk->type, 'session_id 外键应为 ON DELETE CASCADE');
        $this->assertNull(DB::table('user_push_devices')->where('id', $legacyDeviceId)->value('session_id'));

        // 验证 ON DELETE CASCADE：删除绑定的会话行会同步级联清理绑定设备，存量 NULL 行保持兼容不动
        $sessionId = '019a0000-0000-7000-8000-000000000004';
        $cascadedDeviceId = '019a0000-0000-7000-8000-000000000005';
        DB::table('user_refresh_tokens')->insert([
            'id' => $sessionId,
            'user_id' => $legacyUserId,
            'token_hash' => hash('sha256', 'legacy-session'),
            'expires_at' => '2026-12-30 00:00:00+00',
            'created_at' => '2026-12-01 00:00:00+00',
        ]);
        DB::table('user_push_devices')->insert([
            'id' => $cascadedDeviceId,
            'user_id' => $legacyUserId,
            'session_id' => $sessionId,
            'platform' => 'android',
            'vendor' => 'fcm',
            'push_token' => 'cascade-token',
            'device_id' => 'cascade-handset',
            'updated_at' => '2026-12-01 00:00:00+00',
        ]);
        DB::table('user_refresh_tokens')->where('id', $sessionId)->delete();
        $this->assertSame(0, DB::table('user_push_devices')->where('id', $cascadedDeviceId)->count());
        $this->assertSame(1, DB::table('user_push_devices')->where('id', $legacyDeviceId)->count(), '存量 NULL 行不受其他会话删除影响');

        self::rollbackTo(20261207010000);
        $this->assertSame(0, self::columnCount('user_push_devices', 'session_id'));
        $this->assertSame(0, self::indexCount('idx_push_devices_session_id'));

        self::migrate();
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());
    }

    public function testMigrationRefusesWhenLegacyUserHasNoBinding(): void
    {
        self::rollbackTo(IdentityTestApp::MIGRATION_LEGACY_HEAD);
        $this->assertSame(1, self::columnCount('users', 'phone_hash'), '回滚后应恢复 phone_hash');
        self::insertLegacyUser();

        try {
            self::migrate();
            $this->fail('存在无绑定的存量用户时迁移必须中止');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('没有第三方绑定', $e->getMessage());
        }

        // 中止后不做任何变更：前两条新迁移保留，phone_hash 及其唯一索引仍在
        $this->assertSame(self::MIGRATION_CONSENT, self::phinxVersion());
        $this->assertSame(1, self::columnCount('users', 'phone_hash'));
        $this->assertSame(1, self::indexCount('uk_users_phone_hash'));
    }

    public function testMigrationRefusesWhenBindingExistsButConsentMissing(): void
    {
        self::rollbackTo(IdentityTestApp::MIGRATION_LEGACY_HEAD);
        self::insertLegacyUser();
        self::migrate(self::MIGRATION_CONSENT);
        self::insertLegacyBinding();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('缺少协议记录');
        self::migrate();
    }

    public function testMigrationPassesAfterBackfillAndRollbackRestoresPhoneHash(): void
    {
        self::rollbackTo(IdentityTestApp::MIGRATION_LEGACY_HEAD);
        self::insertLegacyUser();
        self::migrate(self::MIGRATION_CONSENT);
        self::insertLegacyBinding();
        DB::table('users')->where('id', self::LEGACY_USER)->update([
            'terms_version' => '1.0',
            'privacy_version' => '1.0',
            'terms_accepted_at' => '2026-12-01 00:00:00+00',
        ]);

        self::migrate();
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, self::phinxVersion());
        $this->assertSame(0, self::columnCount('users', 'phone_hash'));
        $this->assertSame('NO', self::nullable('users', 'terms_version'), '回填后协议列收紧为 NOT NULL');
        $this->assertSame(1, self::rowCount('users'), '回填过的存量用户保留');

        self::rollbackTo(IdentityTestApp::MIGRATION_LEGACY_HEAD);
        $this->assertSame(1, self::columnCount('users', 'phone_hash'));
        $this->assertSame(1, self::indexCount('uk_users_phone_hash'));
        $this->assertSame('YES', self::nullable('users', 'phone_hash'), '回滚只能以可空列恢复 phone_hash');
        $this->assertSame(0, self::socialIdentitiesTableCount(), '回滚后绑定表被删除');

        // 用例结束时把库带回最新版本，不影响其他测试
        self::resetSchema();
    }

    private static function insertLegacyUser(): void
    {
        DB::table('users')->insert([
            'id' => self::LEGACY_USER,
            'phone_hash' => 'legacy-phone-hash',
            'nickname' => 'legacy',
            'created_at' => '2026-12-01 00:00:00+00',
        ]);
    }

    private static function insertLegacyBinding(): void
    {
        DB::table('user_social_identities')->insert([
            'id' => '019a0000-0000-7000-8000-0000000000a1',
            'user_id' => self::LEGACY_USER,
            'provider' => 'wechat',
            'app_id' => 'wx-legacy',
            'openid' => 'o-legacy',
            'created_at' => '2026-12-01 00:00:00+00',
        ]);
    }

    private static function nullable(string $table, string $column): string
    {
        return (string) DB::table('information_schema.columns')
            ->where('table_schema', 'public')->where('table_name', $table)->where('column_name', $column)
            ->value('is_nullable');
    }

    private static function socialIdentitiesTableCount(): int
    {
        return DB::table('information_schema.tables')
            ->where('table_schema', 'public')->where('table_name', 'user_social_identities')
            ->count();
    }

    private static function phinxVersion(): int
    {
        return (int) DB::table('phinxlog')->max('version');
    }
}
