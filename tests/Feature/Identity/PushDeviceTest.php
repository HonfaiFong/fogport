<?php

declare(strict_types=1);

namespace tests\Feature\Identity;

use app\exception\ErrorCode;
use app\Modules\Identity\Model\UserPushDevice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class PushDeviceTest extends IdentityTestCase
{
    public function testAtomicUpsertReassignsSameDeviceAndVendorWithoutEchoingToken(): void
    {
        $first = $this->registerVia()['user']['id'];
        $second = $this->registerVia('wechat', 'bob')['user']['id'];

        $this->assertSame(
            ['platform' => 'ios', 'vendor' => 'fcm', 'device_id' => 'handset'],
            $this->devices->upsert($first, 'ios', 'fcm', 'first-token', 'handset'),
        );
        $id = DB::table('user_push_devices')->value('id');
        DB::table('user_push_devices')->where('id', $id)->update(['updated_at' => '2020-01-01 00:00:00+00']);
        $this->devices->upsert($second, 'android', 'fcm', 'second-token', 'handset');
        $this->devices->upsert($second, 'android', 'fcm', 'rotated-token', 'handset');

        $this->assertSame([], $this->devices->listForUser($first));
        $this->assertSame([[
            'platform' => 'android', 'vendor' => 'fcm', 'push_token' => 'rotated-token', 'device_id' => 'handset',
        ]], $this->devices->listForUser($second));
        $record = UserPushDevice::query()->sole();
        $this->assertSame($id, $record->id);
        $this->assertInstanceOf(Carbon::class, $record->updated_at);
        $this->assertGreaterThan(strtotime('2020-01-01 UTC'), $record->updated_at->timestamp);

        $this->devices->upsert($second, 'android', 'honor', 'another-vendor', 'handset');
        $this->assertSame(2, self::rowCount('user_push_devices'));
    }

    public function testOnlySupportedPlatformVendorPairsAreAccepted(): void
    {
        $userId = $this->registerVia()['user']['id'];
        foreach ([['ios', 'huawei'], ['android', 'apns'], ['android', 'unknown'], ['desktop', 'fcm'], ['IOS', 'apns']] as [$platform, $vendor]) {
            $this->assertBusinessError(
                fn () => $this->devices->upsert($userId, $platform, $vendor, 'token', 'handset'),
                ErrorCode::INVALID_PARAM, 400,
            );
        }
        $this->assertSame(0, self::rowCount('user_push_devices'));
        foreach (['ios' => ['apns', 'fcm'], 'android' => ['fcm', 'huawei', 'xiaomi', 'oppo', 'vivo', 'honor']] as $platform => $vendors) {
            foreach ($vendors as $vendor) {
                $this->devices->upsert($userId, $platform, $vendor, 'token', $platform);
            }
        }
        $this->assertCount(8, $this->devices->listForUser($userId));
    }
}
