<?php

declare(strict_types=1);

namespace tests\Unit\Safety;

use app\Modules\Safety\Model\BannedFingerprint;
use app\Modules\Safety\Service\DeviceFingerprintService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * 设备指纹归档：HMAC-SHA256、载荷前缀与密钥强度。
 * 落库行为（isDeviceBanned / banDevice / liftDeviceBan）在 Feature 测试覆盖，这里不碰数据库。
 */
final class DeviceFingerprintServiceTest extends TestCase
{
    private const string SECRET = 'unit-test-secret-that-is-at-least-32-bytes!';

    public function testHashUsesHmacSha256WithDevicePrefix(): void
    {
        $service = new DeviceFingerprintService(self::SECRET);

        $hash = $service->hash('handset-001');

        $this->assertSame(hash_hmac('sha256', 'DEVICE_ID:handset-001', self::SECRET), $hash);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        $this->assertStringNotContainsString('handset-001', $hash, '原始设备标识绝不出现在归档哈希中');
    }

    public function testHashIsStablePerDeviceAndDiffersAcrossDevicesAndSecrets(): void
    {
        $service = new DeviceFingerprintService(self::SECRET);

        $this->assertSame($service->hash('handset-001'), $service->hash('handset-001'));
        $this->assertNotSame($service->hash('handset-001'), $service->hash('handset-002'));
        $this->assertNotSame(
            $service->hash('handset-001'),
            (new DeviceFingerprintService(str_repeat('x', 40)))->hash('handset-001'),
            '不同密钥必须产生不同归档',
        );
    }

    public function testShortSecretIsRejectedWhenHashing(): void
    {
        $service = new DeviceFingerprintService('too-short-secret');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('HMAC 密钥至少需要 32 字节');
        $service->hash('handset-001');
    }

    public function testTypeConstantMatchesMigrationContract(): void
    {
        $this->assertSame('DEVICE_ID', BannedFingerprint::TYPE_DEVICE_ID);
    }
}
