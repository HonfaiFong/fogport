<?php

declare(strict_types=1);

namespace tests\Feature\Safety;

use app\Modules\Safety\Facade\SafetyFacadeInterface;
use app\Modules\Safety\Model\BannedFingerprint;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use support\Container;

/**
 * 设备指纹封禁：HMAC 归档、登记幂等（永久 / 最晚截止）、解封与过期语义。
 */
final class DeviceFingerprintTest extends SafetyTestCase
{
    public function testBanDevicePersistsHashWithoutRawIdAndBlocksQueries(): void
    {
        $sourceUserId = UuidV7::generate();
        $this->assertFalse($this->fingerprints->isDeviceBanned('handset-001'));

        $this->fingerprints->banDevice('handset-001', 'fraud_signals', sourceUserId: $sourceUserId);

        $this->assertTrue($this->fingerprints->isDeviceBanned('handset-001'));
        $row = DB::table('banned_fingerprints')->where('type', BannedFingerprint::TYPE_DEVICE_ID)->first();
        $this->assertSame($this->fingerprints->hash('handset-001'), $row->value_hash);
        $this->assertStringNotContainsString('handset-001', (string) $row->value_hash, '原始设备标识不落库');
        $this->assertSame($sourceUserId, $row->source_user_id);
        $this->assertSame('fraud_signals', $row->reason);
        $this->assertNull($row->expires_at, '未指定截止时间为永久封禁');
        $this->assertNull($row->lifted_at);

        // 其他设备不受影响
        $this->assertFalse($this->fingerprints->isDeviceBanned('handset-002'));
    }

    public function testReBanningKeepsPermanentOverExpiryAndLatestExpiryOverEarlier(): void
    {
        $this->fingerprints->banDevice('handset-dup', 'first', CarbonImmutable::now()->addDays(3));
        $this->assertSame(1, self::rowCount('banned_fingerprints'));
        $firstExpiry = DB::table('banned_fingerprints')->value('expires_at');

        // 更晚的截止时间覆盖：保留最晚 expires_at
        $this->fingerprints->banDevice('handset-dup', 'second', CarbonImmutable::now()->addDays(10));
        $this->assertSame(1, self::rowCount('banned_fingerprints'), '部分唯一索引防重复登记');
        $this->assertGreaterThan($firstExpiry, DB::table('banned_fingerprints')->value('expires_at'), '重复登记保留最晚截止时间');

        // 永久封禁覆盖一切：expires_at 置回 NULL
        $this->fingerprints->banDevice('handset-dup', 'permanent');
        $this->assertNull(DB::table('banned_fingerprints')->value('expires_at'));

        // 已永久封禁的设备再次带截止时间登记仍是永久
        $this->fingerprints->banDevice('handset-dup', 'again', CarbonImmutable::now()->addDays(1));
        $this->assertNull(DB::table('banned_fingerprints')->value('expires_at'));
        $this->assertSame('again', DB::table('banned_fingerprints')->value('reason'), '原因与来源随最后一次登记更新');
    }

    public function testLiftDeviceBanClearsActiveFlagAndAllowsReBan(): void
    {
        $this->fingerprints->banDevice('handset-lift', 'abuse');
        $this->assertTrue($this->fingerprints->isDeviceBanned('handset-lift'));

        $this->fingerprints->liftDeviceBan('handset-lift');

        $this->assertFalse($this->fingerprints->isDeviceBanned('handset-lift'));
        $this->assertNotNull(DB::table('banned_fingerprints')->value('lifted_at'));

        // 解封后重新登记：写入新的生效标记（部分唯一索引只覆盖未解封行）
        $this->fingerprints->banDevice('handset-lift', 're-offense');
        $this->assertTrue($this->fingerprints->isDeviceBanned('handset-lift'));
        $this->assertSame(2, self::rowCount('banned_fingerprints'));
    }

    public function testExpiredMarkNoLongerBlocks(): void
    {
        // 直接登记一条已过期的标记（expires_at 在过去）
        $this->fingerprints->banDevice('handset-expired', 'expired-anyway', CarbonImmutable::now()->subMinute());

        $this->assertFalse($this->fingerprints->isDeviceBanned('handset-expired'), '过期标记不再拦截');
        $row = DB::table('banned_fingerprints')->first();
        $this->assertNull($row->lifted_at, '过期不等于解封，保留原始登记');
    }

    /** 后续模块（Admin 等）统一经 SafetyFacadeInterface 调用：三个设备指纹方法全部正确委托 */
    public function testSafetyFacadeDelegatesDeviceFingerprintMethods(): void
    {
        $facade = Container::get(SafetyFacadeInterface::class);
        $this->assertFalse($facade->isDeviceBanned('facade-device'));

        $facade->banDevice('facade-device', 'facade-ban', CarbonImmutable::now()->addDay(), UuidV7::generate());
        $this->assertTrue($facade->isDeviceBanned('facade-device'), '门面 banDevice 后设备生效封禁');
        $row = DB::table('banned_fingerprints')->where('reason', 'facade-ban')->first();
        $this->assertNotNull($row);
        $this->assertSame($this->fingerprints->hash('facade-device'), $row->value_hash, '门面写入的仍是 HMAC 归档');

        $facade->liftDeviceBan('facade-device');
        $this->assertFalse($facade->isDeviceBanned('facade-device'), '门面 liftDeviceBan 解封生效');
    }
}
