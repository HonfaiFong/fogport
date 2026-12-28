<?php

declare(strict_types=1);

namespace tests\Feature\Chat;

use app\Modules\Can\Facade\CanDeletionFacade;
use app\Modules\Can\Model\Can;
use app\Modules\Can\Model\Comment;
use app\Modules\Can\Model\PendingPoolRemoval;
use app\Modules\Chat\Facade\ChatDeletionFacade;
use app\Modules\Chat\Model\Conversation;
use app\Modules\Chat\Model\ConversationMember;
use app\Modules\Chat\Model\FlashRequest;
use app\Modules\Chat\Model\Message;
use app\Modules\Identity\Facade\DeletionFacade;
use app\Modules\Identity\Facade\PushDeviceFacade;
use app\Modules\Identity\Model\User;
use app\Modules\Identity\Model\UserPushDevice;
use app\Modules\Identity\Service\PushDeviceService;
use app\Modules\Media\Model\MediaAsset;
use app\Modules\Media\Model\MediaCleanup;
use app\Modules\Safety\Facade\BlockHistory;
use app\Modules\Safety\Model\BlockRevision;
use app\support\Realtime\Presence;
use app\support\UuidV7;
use Illuminate\Database\Query\Expression;
use tests\Support\HttpKernel;
use tests\Support\IdentityTestApp;

final class DeliveryTest extends ChatTestCase
{
    public function testAnnouncementReadIsPersonal(): void
    {
        $a = $this->makeCanUser();
        $b = $this->makeCanUser();
        $id = \app\Modules\Notification\Facade\InboxFacade::publish('通知', '测试公告', 1);
        $url = "/v1/announcements/$id/read";
        $before = $this->getJson($a, '/v1/announcements')['unread'];
        $this->assertGreaterThan(0, $before);
        $response = $this->kernel()->request('POST', $url, ['token' => $a['token'], 'json' => new \stdClass()]);
        self::assertSame(204, $response->status(), $response->rawBody());
        self::assertSame($before - 1, $this->getJson($a, '/v1/announcements')['unread']);
        self::assertSame($before, $this->getJson($b, '/v1/announcements')['unread']);
    }

    public function testFlashOnlyMatchesSubscribedRealUsersAndExpires(): void
    {
        $a = $this->makeCanUser();
        $b = $this->makeCanUser();
        $join = function (array $me, string $socket) {
            $data = ['client_request_id' => UuidV7::generate(), 'tag' => '闲聊', 'socket_id' => $socket];
            Presence::authorize($me['id'], $this->sidOf($me['session']), $socket);
            $this->postJson($me, '/v1/flash-match', $data, 403);
            Presence::subscribe('private-user-' . $me['id'], $socket);

            return $this->postRaw($me, '/v1/flash-match', $data, 202);
        };
        for ($i = 0; $i < 26; ++$i) {
            FlashRequest::query()->insert([
                'id' => UuidV7::generate(), 'user_id' => UuidV7::generate(), 'sid' => UuidV7::generate(),
                'socket_id' => "555.$i", 'client_request_id' => UuidV7::generate(), 'tag' => '闲聊', 'state' => 'WAITING',
            ]);
        }
        $first = $join($a, '111.1');
        self::assertSame('WAITING', $first['state']);
        $second = $join($b, '222.2');
        self::assertSame('MATCHED', $second['state']);
        $id = $second['conversation_id'];
        self::assertSame(2, ConversationMember::query()->where('conversation_id', $id)->where('initial_mode', 'REAL')->count());
        $this->sendViaHttp($a, $id);
        Conversation::query()->where('id', $id)->update(['last_msg_at' => new Expression("clock_timestamp() - interval '5 minutes'")]);
        self::assertSame('ENDED', $this->getJson($b, "/v1/flash-match/{$second['request_id']}")['state']);
        self::assertTrue(\app\Modules\Chat\Model\Conversation::query()->whereKey($id)->exists());
        \support\Container::get(\app\Modules\Chat\Service\FlashService::class)->sweep();
        self::assertFalse(Message::query()->where('conversation_id', $id)->exists());
        self::assertFalse(Conversation::query()->where('id', $id)->exists());
    }

    public function testMediaWorkerBindsAndCleansImage(): void
    {
        $this->makeSea(1);
        $a = $this->makeCanUser();
        $b = $this->makeCanUser();
        $id = UuidV7::generate();
        $store = new class implements \app\Modules\Media\Contract\MediaStorage {
            public array $objects = [];
            public bool $failThumbnail = false;

            public function upload(string $key, string $mime, int $size, int $ttl): array
            {
                return ['upload_url' => 'test://' . $key];
            }

            public function read(string $key, int $limit): string
            {
                return $this->objects[$key];
            }

            public function write(string $key, string $bytes, string $mime): void
            {
                if ($this->failThumbnail && str_ends_with($key, '.thumb')) {
                    throw new \RuntimeException('模拟缩略图上传失败');
                }
                $this->objects[$key] = $bytes;
            }

            public function delete(string $key): void
            {
                unset($this->objects[$key]);
            }

            public function url(string $key, int $ttl): string
            {
                return 'test://' . $key;
            }
        };
        $container = \Illuminate\Container\Container::getInstance();
        $container->instance(\app\Modules\Media\Contract\MediaStorage::class, $store);
        try {
            ob_start();
            imagepng(imagecreatetruecolor(30, 20));
            $store->objects["tmp/$id"] = ob_get_clean();
            MediaAsset::query()->insert([
                'id' => $id, 'owner_id' => $a['id'], 'client_upload_id' => UuidV7::generate(),
                'purpose' => 'CAN_IMAGE', 'state' => 'VERIFYING', 'mime' => 'image/png',
                'size_bytes' => strlen($store->objects["tmp/$id"]), 'expires_at' => new Expression("now() + interval '1 hour'"),
            ]);
            $worker = new \app\Modules\Media\Service\MediaService();
            $store->failThumbnail = true;
            $worker->process($id);
            self::assertSame('VERIFYING', $worker->status($a['id'], $id)['state']);
            $orphan = MediaCleanup::query()->where('object_key', 'like', 'clean/%')->pluck('object_key');
            self::assertCount(2, $orphan);
            $store->failThumbnail = false;
            MediaAsset::query()->whereKey($id)->update(['lease_until' => null]);
            $worker->process($id);
            self::assertSame('READY', $worker->status($a['id'], $id)['state']);
            MediaCleanup::query()->whereKey($orphan->all())->update(['due_at' => new Expression('now()')]);
            foreach ($orphan as $key) {
                $worker->cleanup($key);
            }
            self::assertCount(3, $store->objects);
            HttpKernel::configurePush(['MEDIA_CAN_IMAGE_ENABLED' => 'false']);
            try {
                $this->postJson($a, '/v1/cans', ['identity_mode' => 'REAL', 'sea_id' => 1,
                    'content' => '测试', 'media_ids' => [$id]], 503);
            } finally {
                HttpKernel::configurePush(['MEDIA_CAN_IMAGE_ENABLED' => 'true']);
            }
            $view = $this->createCanViaHttp($a, ['media_ids' => [$id]]);
            self::assertSame(30, $view['media_items'][0]['width']);
            $url = "/v1/cans/{$view['id']}/media/$id";
            self::assertSame(60, $this->getJson($b, $url)['expires_in']);
            $response = $this->kernel()->request('DELETE', "/v1/cans/{$view['id']}", ['token' => $a['token']]);
            self::assertSame(204, $response->status());
            self::assertSame(404, $this->kernel()->request('GET', $url, ['token' => $b['token']])->status());
            $worker->process($id);
            self::assertSame([], $store->objects);
            $store->objects["tmp/$id"] = 'replay';
            MediaCleanup::query()->whereKey("tmp/$id")->update(['due_at' => new Expression('now()')]);
            $worker->cleanup("tmp/$id");
            self::assertSame([], $store->objects);
            $failed = UuidV7::generate();
            $store->objects["tmp/$failed"] = 'wrong';
            MediaAsset::query()->insert([
                'id' => $failed, 'owner_id' => $a['id'], 'client_upload_id' => UuidV7::generate(),
                'purpose' => 'CAN_IMAGE', 'state' => 'VERIFYING', 'mime' => 'image/png', 'attempts' => 5,
                'size_bytes' => 5, 'expires_at' => new Expression('now()'),
            ]);
            $worker->process($failed);
            self::assertSame('REJECTED', $worker->status($a['id'], $failed)['state']);
            $worker->process($failed);
            self::assertSame('DELETED', $worker->status($a['id'], $failed)['state']);
        } finally {
            $container->forgetInstance(\app\Modules\Media\Contract\MediaStorage::class);
        }
    }

    public function testFlashReconnectThenTimeout(): void
    {
        $a = $this->makeCanUser();
        $b = $this->makeCanUser();
        foreach ([$a, $b] as $i => $me) {
            $socket = "901.$i";
            Presence::authorize($me['id'], $this->sidOf($me['session']), $socket);
            Presence::subscribe('private-user-' . $me['id'], $socket);
            $result = $this->postRaw($me, '/v1/flash-match', [
                'client_request_id' => UuidV7::generate(), 'tag' => '倾诉', 'socket_id' => $socket,
            ], 202);
        }
        $path = "/v1/flash-match/{$result['request_id']}";
        $channel = 'private-user-' . $b['id'];
        Presence::heartbeat($channel, '901.1', true);
        self::assertSame('MATCHED', $this->getJson($b, $path)['state']);
        $query = FlashRequest::query()->where('id', $result['request_id']);
        self::assertNull($query->value('disconnect_at'));
        \support\Container::get(\app\Modules\Chat\Service\FlashService::class)->sweep();
        self::assertNotNull($query->value('disconnect_at'));
        Presence::authorize($b['id'], $this->sidOf($b['session']), '902.1');
        Presence::subscribe($channel, '902.1');
        $this->postRaw($b, "$path/reconnect", ['socket_id' => '902.1'], 200);
        self::assertNull($query->value('disconnect_at'));
        $query->update(['disconnect_at' => new Expression("clock_timestamp() - interval '60 seconds'")]);
        self::assertSame('ENDED', $this->getJson($b, $path)['state']);
    }

    public function testVoiceBindingAndReplay(): void
    {
        ['author' => $a, 'initiator' => $b, 'conversation' => $conversation] = $this->makeConversation();
        $id = UuidV7::generate();
        MediaAsset::query()->insert([
            'id' => $id, 'owner_id' => $a['id'], 'client_upload_id' => UuidV7::generate(),
            'purpose' => 'CHAT_VOICE', 'state' => 'READY', 'mime' => 'audio/mp4', 'duration_ms' => 2300,
            'size_bytes' => 8000, 'object_key' => $id, 'expires_at' => new Expression("now() + interval '1 hour'"),
        ]);
        $msg = ['client_msg_id' => 'voice-1', 'msg_type' => 'VOICE', 'body' => ['media_id' => $id]];
        $this->postJson($b, "/v1/conversations/{$conversation['id']}/messages", $msg, 409);
        $this->sendViaHttp($a, $conversation['id'], $msg);
        $this->sendViaHttp($a, $conversation['id'], $msg, 200);
        self::assertSame(1, Message::query()->where('conversation_id', $conversation['id'])->count());
        $this->messages->recall($a['id'], $conversation['id'], 1);
        self::assertSame('DELETE_PENDING', MediaAsset::query()->where('id', $id)->value('state'));
    }

    public function testOnlyRealCansAndMutuallyDeletedChatsAreErased(): void
    {
        ['author' => $a, 'initiator' => $b, 'conversation' => $conversation, 'can' => $can] = $this->makeConversation();
        $id = $conversation['id'];
        $this->sendViaHttp($b, $id);
        $messageId = Message::query()->where('conversation_id', $id)->value('id');
        $push = new \app\Modules\Chat\Facade\ChatPushFacade($this->safetyFacade());
        self::assertSame($a['id'], $push->recipient($messageId));
        $this->messages->markRead($a['id'], $id, 1);
        self::assertNull($push->recipient($messageId));
        $persona = $this->createPersonaViaHttp($a);
        $kept = $this->createCanViaHttp($a, ['identity_mode' => 'PERSONA', 'persona_id' => $persona['id']]);
        foreach ([$kept['id'], $can['id']] as $parent) {
            $this->postRaw($b, "/v1/cans/$parent/comments", ['content' => '保留规则', 'identity_mode' => 'REAL'], 201);
        }
        User::query()->where('id', $a['id'])->update(['purge_at' => new Expression('now()')]);
        $this->account->finalizeDue();
        CanDeletionFacade::purge($a['id']);
        self::assertTrue(PendingPoolRemoval::query()->whereKey($can['id'])->exists());
        CanDeletionFacade::flushRemovals();
        self::assertFalse(PendingPoolRemoval::query()->whereKey($can['id'])->exists());
        self::assertFalse(Can::query()->where('id', $can['id'])->exists());
        self::assertTrue(Can::query()->where('id', $kept['id'])->exists());
        self::assertFalse(Comment::query()->where('can_id', $can['id'])->exists());
        self::assertTrue(Comment::query()->where('can_id', $kept['id'])->exists());
        $purge = new ChatDeletionFacade($this->safetyFacade());
        $purge->purge($a['id']);
        self::assertTrue(Message::query()->where('conversation_id', $id)->exists());
        User::query()->where('id', $b['id'])->update(['purge_at' => new Expression('now()')]);
        $this->account->finalizeDue();
        $purge->purge($b['id']);
        self::assertFalse(Message::query()->where('conversation_id', $id)->exists());
    }

    public function testExpiredDisconnectCannotBeRevivedBeforeSweep(): void
    {
        $a = $this->makeCanUser();
        $b = $this->makeCanUser();
        foreach ([$a, $b] as $i => $me) {
            $socket = "888.$i";
            Presence::authorize($me['id'], $this->sidOf($me['session']), $socket);
            Presence::subscribe('private-user-' . $me['id'], $socket);
            $result = $this->postRaw($me, '/v1/flash-match', [
                'client_request_id' => UuidV7::generate(), 'tag' => '倾诉', 'socket_id' => $socket,
            ], 202);
        }
        $channel = 'private-user-' . $b['id'];
        Presence::heartbeat($channel, '888.1', true);
        \support\Redis::setex("ws:left:{$b['id']}:888.1", 420, (string) (time() - 61));
        Presence::authorize($b['id'], $this->sidOf($b['session']), '999.1');
        Presence::subscribe($channel, '999.1');
        $this->sendViaHttp($a, $result['conversation_id'], [], 404);
        $response = $this->postRaw($b, "/v1/flash-match/{$result['request_id']}/reconnect", ['socket_id' => '999.1'], 200);
        self::assertSame('ENDED', $response['state']);
        self::assertFalse(Conversation::query()->whereKey($result['conversation_id'])->exists());
    }

    public function testLostBlockCallbackCannotRestoreConsentAndDeletedPeerAllowsClose(): void
    {
        ['author' => $a, 'initiator' => $b, 'conversation' => $conversation] = $this->makeConversation();
        $base = '/v1/conversations/' . $conversation['id'];
        $this->postRaw($a, "$base/close", ['close_version' => 0], 200);
        $this->postRaw($a, "$base/reopen", ['close_version' => 1], 200);
        BlockRevision::query()->insert(['pair_key' => BlockHistory::key($a['id'], $b['id']), 'revision' => UuidV7::generate()]);
        self::assertTrue($this->postRaw($b, "$base/reopen", ['close_version' => 1], 200)['closed']);
        self::assertFalse($this->postRaw($a, "$base/reopen", ['close_version' => 1], 200)['closed']);
        User::query()->whereKey($a['id'])->update(['purge_at' => new Expression('now()')]);
        $this->account->finalizeDue();
        self::assertTrue($this->postRaw($b, "$base/close", ['close_version' => 2], 200)['closed']);
        $this->postJson($b, "$base/reopen", ['close_version' => 3], 404);
    }

    public function testHistoricalDeletionAndRetryIsolation(): void
    {
        $a = UuidV7::generate();
        $b = UuidV7::generate();
        self::assertTrue(DeletionFacade::recordHistorical($a));
        self::assertFalse(DeletionFacade::recordHistorical($a));
        self::assertTrue(DeletionFacade::recordHistorical($b));
        DeletionFacade::retry($a, new \RuntimeException());
        self::assertSame([$b], DeletionFacade::pending());
        $this->expectException(\InvalidArgumentException::class);
        DeletionFacade::recordHistorical($this->makeCanUser()['id']);
    }

    public function testPushFansOutWithoutTokensAndInvalidationRespectsRebinding(): void
    {
        ['author' => $a, 'initiator' => $b, 'conversation' => $conversation] = $this->makeConversation();
        $this->sendViaHttp($b, $conversation['id']);
        $id = Message::query()->where('conversation_id', $conversation['id'])->value('id');
        $devices = new PushDeviceService();
        $sid = $this->sidOf($a['session']);
        foreach (['one', 'two'] as $device) {
            $devices->upsert($a['id'], $sid, 'android', 'fcm', "secret-$device", $device);
        }
        $queue = '{redis-queue}-waitingpush-high';
        IdentityTestApp::redis()->command('del', [$queue]);
        HttpKernel::configurePush(['OFFLINE_PUSH_ENABLED' => 'true', 'OFFLINE_PUSH_ENDPOINT' => 'https://gateway.invalid',
            'OFFLINE_PUSH_TOKEN' => 'test-only']);
        try {
            $consumer = new \app\queue\redis\fast\PushConsumer();
            $channel = 'private-user-' . $a['id'];
            Presence::authorize($a['id'], $sid, '350.1');
            Presence::subscribe($channel, '350.1');
            $consumer->consume(['id' => $id, 'kind' => 'chat']);
            self::assertSame(0, IdentityTestApp::redis()->command('llen', [$queue]));
            Presence::heartbeat($channel, '350.1', true);
            Presence::authorize($a['id'], UuidV7::generate(), '350.2');
            Presence::subscribe($channel, '350.2');
            $consumer->consume(['id' => $id, 'kind' => 'chat']);
            $jobs = IdentityTestApp::redis()->command('lrange', [$queue, 0, -1]);
            self::assertCount(2, $jobs);
            self::assertStringNotContainsString('secret-', implode('', $jobs));
            $old = $devices->listForUser($a['id'])[0];
            $devices->upsert($a['id'], $sid, 'android', 'fcm', 'replacement', $old['device_id']);
            PushDeviceFacade::remove($a['id'], $old);
            self::assertSame(2, UserPushDevice::query()->where('user_id', $a['id'])->count());
            PushDeviceFacade::remove($a['id'], $devices->listForUser($a['id'])[0]);
            self::assertCount(1, $devices->listForUser($a['id']));
        } finally {
            HttpKernel::configurePush(['OFFLINE_PUSH_ENABLED' => 'false', 'OFFLINE_PUSH_ENDPOINT' => '', 'OFFLINE_PUSH_TOKEN' => '']);
        }
    }

    public function testFlashLeaveErasesBothSidesImmediately(): void
    {
        $a = $this->makeCanUser();
        $b = $this->makeCanUser();
        foreach ([$a, $b] as $i => $me) {
            $socket = "777.$i";
            Presence::authorize($me['id'], $this->sidOf($me['session']), $socket);
            Presence::subscribe('private-user-' . $me['id'], $socket);
            $input = ['client_request_id' => UuidV7::generate(), 'tag' => '倾听', 'socket_id' => $socket];
            $this->postJson($me, '/v1/flash-match', $input + ['identity_mode' => 'PERSONA'], 400);
            $requests[] = $this->postRaw($me, '/v1/flash-match', $input, 202);
        }
        $id = $requests[1]['conversation_id'];
        $this->sendViaHttp($a, $id);
        self::assertSame('ENDED', $this->postEmptyObject($a, "/v1/flash-match/{$requests[0]['request_id']}/leave")['state']);
        self::assertSame('ENDED', $this->getJson($b, "/v1/flash-match/{$requests[1]['request_id']}")['state']);
        self::assertFalse(Message::query()->where('conversation_id', $id)->exists());
        self::assertFalse(ConversationMember::query()->where('conversation_id', $id)->exists());
        $this->sendViaHttp($b, $id, [], 404);
    }

    public function testImageAndAvatarFromUploadToPrivateReadAndRelease(): void
    {
        ['author' => $a, 'initiator' => $b, 'conversation' => $conversation] = $this->makeConversation();
        $other = $this->makeCanUser();
        $container = \Illuminate\Container\Container::getInstance();
        $storage = $this->createStub(\app\Modules\Media\Contract\MediaStorage::class);
        ob_start();
        imagepng(imagecreatetruecolor(24, 24));
        $raw = ob_get_clean();
        $storage->method('read')->willReturn($raw);
        $storage->method('url')->willReturn('test://signed');
        $storage->method('upload')->willReturn(['upload_url' => 'test://upload']);
        $container->instance(\app\Modules\Media\Contract\MediaStorage::class, $storage);
        HttpKernel::configurePush(['QUEUE_SLOW_ENABLED' => 'true']);
        try {
            foreach (['AVATAR', 'CHAT_IMAGE'] as $purpose) {
                $input = ['purpose' => $purpose, 'client_upload_id' => UuidV7::generate(),
                    'mime' => 'image/png', 'size_bytes' => strlen($raw)];
                $id = $this->postRaw($a, '/v1/media/presign', $input, 201)['media_id'];
                self::assertSame($id, $this->postRaw($a, '/v1/media/presign', $input, 201)['media_id']);
                self::assertSame('VERIFYING', $this->postEmptyObject($a, "/v1/media/$id/complete", 202)['state']);
                (new \app\Modules\Media\Service\MediaService())->process($id);
                self::assertSame('READY', $this->getJson($a, "/v1/media/$id")['state']);
                $ids[$purpose] = $id;
            }
            $patch = fn ($id) => $this->kernel()->request('PATCH', '/v1/me', [
                'token' => $a['token'], 'json' => ['avatar_media_id' => $id],
            ]);
            $avatar = $patch($ids['AVATAR']);
            self::assertSame(200, $avatar->status(), $avatar->rawBody());
            $url = $avatar->json()['data']['avatar_url'];
            self::assertSame('test://signed', $this->getJson($b, $url)['url']);
            self::assertSame(200, $patch(null)->status());
            self::assertSame(404, $this->kernel()->request('GET', $url, ['token' => $b['token']])->status());
            $this->sendViaHttp($a, $conversation['id'], ['msg_type' => 'IMAGE', 'body' => ['media_id' => $ids['CHAT_IMAGE']]]);
            $path = "/v1/conversations/{$conversation['id']}/messages/1/media";
            self::assertSame('test://signed', $this->getJson($b, $path)['thumbnail_url']);
            self::assertSame(404, $this->kernel()->request('GET', $path, ['token' => $other['token']])->status());
            $this->messages->recall($a['id'], $conversation['id'], 1);
            self::assertSame(404, $this->kernel()->request('GET', $path, ['token' => $b['token']])->status());
            self::assertSame(2, MediaAsset::query()->whereKey(array_values($ids))->where('state', 'DELETE_PENDING')->count());
        } finally {
            HttpKernel::configurePush(['QUEUE_SLOW_ENABLED' => 'false']);
            $container->forgetInstance(\app\Modules\Media\Contract\MediaStorage::class);
        }
    }
}
