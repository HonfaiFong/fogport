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
    private const LEGACY_USER = '019a0000-0000-7000-8000-000000000001';

    /** 协议列加入之后、移除 phone_hash 之前的版本 */
    private const MIGRATION_CONSENT = 20261201010100;

    protected function setUp(): void
    {
        // 上一条用例可能把库留在旧版本并留有存量用户，先整体重置
        IdentityTestApp::boot();
        static::resetSchema();
        parent::setUp();
    }

    public function testFreshDatabaseMigratesToIdentitySchema(): void
    {
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, static::phinxVersion());
        // 手机号登录已下线
        $this->assertSame(0, static::columnCount('users', 'phone_hash'));
        $this->assertSame(0, static::indexCount('uk_users_phone_hash'));
        // 注册协议记录必须有值
        foreach (['terms_version', 'privacy_version', 'terms_accepted_at'] as $column) {
            $this->assertSame('NO', static::nullable('users', $column), "users.$column 应为 NOT NULL");
        }
        // 第三方身份绑定表：两个唯一约束 + 级联外键
        $this->assertSame('NO', static::nullable('user_social_identities', 'openid'));
        $this->assertSame(1, static::indexCount('uk_social_identities_provider_app_openid'));
        $this->assertSame(1, static::indexCount('uk_social_identities_user_provider'));
        $cascade = DB::selectOne("SELECT confdeltype AS type FROM pg_constraint WHERE conname = 'fk_social_identities_user_id'");
        $this->assertSame('c', $cascade->type, '外键应为 ON DELETE CASCADE');
    }

    public function testMigrationRefusesWhenLegacyUserHasNoBinding(): void
    {
        static::rollbackTo(IdentityTestApp::MIGRATION_LEGACY_HEAD);
        $this->assertSame(1, static::columnCount('users', 'phone_hash'), '回滚后应恢复 phone_hash');
        static::insertLegacyUser();

        try {
            static::migrate();
            $this->fail('存在无绑定的存量用户时迁移必须中止');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('没有第三方绑定', $e->getMessage());
        }

        // 中止后不做任何变更：前两条新迁移保留，phone_hash 及其唯一索引仍在
        $this->assertSame(self::MIGRATION_CONSENT, static::phinxVersion());
        $this->assertSame(1, static::columnCount('users', 'phone_hash'));
        $this->assertSame(1, static::indexCount('uk_users_phone_hash'));
    }

    public function testMigrationRefusesWhenBindingExistsButConsentMissing(): void
    {
        static::rollbackTo(IdentityTestApp::MIGRATION_LEGACY_HEAD);
        static::insertLegacyUser();
        static::migrate(self::MIGRATION_CONSENT);
        static::insertLegacyBinding();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('缺少协议记录');
        static::migrate();
    }

    public function testMigrationPassesAfterBackfillAndRollbackRestoresPhoneHash(): void
    {
        static::rollbackTo(IdentityTestApp::MIGRATION_LEGACY_HEAD);
        static::insertLegacyUser();
        static::migrate(self::MIGRATION_CONSENT);
        static::insertLegacyBinding();
        DB::table('users')->where('id', self::LEGACY_USER)->update([
            'terms_version' => '1.0',
            'privacy_version' => '1.0',
            'terms_accepted_at' => '2026-12-01 00:00:00+00',
        ]);

        static::migrate();
        $this->assertSame(IdentityTestApp::MIGRATION_HEAD, static::phinxVersion());
        $this->assertSame(0, static::columnCount('users', 'phone_hash'));
        $this->assertSame('NO', static::nullable('users', 'terms_version'), '回填后协议列收紧为 NOT NULL');
        $this->assertSame(1, static::rowCount('users'), '回填过的存量用户保留');

        static::rollbackTo(IdentityTestApp::MIGRATION_LEGACY_HEAD);
        $this->assertSame(1, static::columnCount('users', 'phone_hash'));
        $this->assertSame(1, static::indexCount('uk_users_phone_hash'));
        $this->assertSame('YES', static::nullable('users', 'phone_hash'), '回滚只能以可空列恢复 phone_hash');
        $this->assertSame(0, static::tableCount('user_social_identities'), '回滚后绑定表被删除');

        // 用例结束时把库带回最新版本，不影响其他测试
        static::resetSchema();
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

    private static function tableCount(string $table): int
    {
        return (int) DB::table('information_schema.tables')
            ->where('table_schema', 'public')->where('table_name', $table)
            ->count();
    }

    private static function phinxVersion(): int
    {
        return (int) DB::table('phinxlog')->max('version');
    }
}
