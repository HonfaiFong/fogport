<?php

declare(strict_types=1);

namespace tests\Feature\Chat;

use app\Modules\Can\Facade\CanDeletionFacade;
use app\Modules\Chat\Facade\ChatDeletionFacade;
use app\support\Realtime\Presence;
use app\support\UuidV7;
use Illuminate\Support\Facades\DB;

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
        $first = $join($a, '111.1');
        self::assertSame('WAITING', $first['state']);
        $second = $join($b, '222.2');
        self::assertSame('MATCHED', $second['state']);
        $id = $second['conversation_id'];
        self::assertSame(2, DB::table('conversation_members')->where('conversation_id', $id)->where('initial_mode', 'REAL')->count());
        $this->sendViaHttp($a, $id);
        DB::table('conversations')->where('id', $id)->update(['last_msg_at' => DB::raw("clock_timestamp() - interval '5 minutes'")]);
        $this->getJson($b, "/v1/flash-match/{$second['request_id']}");
        self::assertFalse(DB::table('messages')->where('conversation_id', $id)->exists());
        self::assertFalse(DB::table('conversations')->where('id', $id)->exists());
    }

    public function testMediaWorkerBindsAndCleansImage(): void
    {
        $this->makeSea(1);
        $a = $this->makeCanUser();
        $b = $this->makeCanUser();
        $id = UuidV7::generate();
        $store = new class implements \app\Modules\Media\Contract\MediaStorage {
            public array $objects = [];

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
            DB::table('media_assets')->insert([
                'id' => $id, 'owner_id' => $a['id'], 'client_upload_id' => UuidV7::generate(),
                'purpose' => 'CAN_IMAGE', 'state' => 'VERIFYING', 'mime' => 'image/png',
                'size_bytes' => strlen($store->objects["tmp/$id"]), 'expires_at' => DB::raw("now() + interval '1 hour'"),
            ]);
            $worker = new \app\Modules\Media\Service\MediaService();
            $worker->process($id);
            $view = $this->createCanViaHttp($a, ['media_ids' => [$id]]);
            self::assertSame(30, $view['media_items'][0]['width']);
            $url = "/v1/cans/{$view['id']}/media/$id";
            self::assertSame(60, $this->getJson($b, $url)['expires_in']);
            $response = $this->kernel()->request('DELETE', "/v1/cans/{$view['id']}", ['token' => $a['token']]);
            self::assertSame(204, $response->status());
            self::assertSame(404, $this->kernel()->request('GET', $url, ['token' => $b['token']])->status());
            $worker->process($id);
            self::assertSame([], $store->objects);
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
        $query = DB::table('flash_requests')->where('id', $result['request_id']);
        self::assertNotNull($query->value('disconnect_at'));
        Presence::authorize($b['id'], $this->sidOf($b['session']), '902.1');
        Presence::subscribe($channel, '902.1');
        $this->postRaw($b, "$path/reconnect", ['socket_id' => '902.1'], 200);
        self::assertNull($query->value('disconnect_at'));
        $query->update(['disconnect_at' => DB::raw("clock_timestamp() - interval '60 seconds'")]);
        self::assertSame('ENDED', $this->getJson($b, $path)['state']);
    }

    public function testVoiceBindingAndReplay(): void
    {
        ['author' => $a, 'initiator' => $b, 'conversation' => $conversation] = $this->makeConversation();
        $id = UuidV7::generate();
        DB::table('media_assets')->insert([
            'id' => $id, 'owner_id' => $a['id'], 'client_upload_id' => UuidV7::generate(),
            'purpose' => 'CHAT_VOICE', 'state' => 'READY', 'mime' => 'audio/mp4', 'duration_ms' => 2300,
            'size_bytes' => 8000, 'object_key' => $id, 'expires_at' => DB::raw("now() + interval '1 hour'"),
        ]);
        $msg = ['client_msg_id' => 'voice-1', 'msg_type' => 'VOICE', 'body' => ['media_id' => $id]];
        $this->postJson($b, "/v1/conversations/{$conversation['id']}/messages", $msg, 409);
        $this->sendViaHttp($a, $conversation['id'], $msg);
        $this->sendViaHttp($a, $conversation['id'], $msg, 200);
        self::assertSame(1, DB::table('messages')->where('conversation_id', $conversation['id'])->count());
        $this->messages->recall($a['id'], $conversation['id'], 1);
        self::assertSame('DELETE_PENDING', DB::table('media_assets')->where('id', $id)->value('state'));
    }

    public function testOnlyRealCansAndMutuallyDeletedChatsAreErased(): void
    {
        ['author' => $a, 'initiator' => $b, 'conversation' => $conversation, 'can' => $can] = $this->makeConversation();
        $id = $conversation['id'];
        $this->sendViaHttp($b, $id);
        $messageId = DB::table('messages')->where('conversation_id', $id)->value('id');
        $push = new \app\Modules\Chat\Facade\ChatPushFacade($this->safetyFacade());
        self::assertSame($a['id'], $push->recipient($messageId));
        $this->messages->markRead($a['id'], $id, 1);
        self::assertNull($push->recipient($messageId));
        $persona = $this->createPersonaViaHttp($a);
        $kept = $this->createCanViaHttp($a, ['identity_mode' => 'PERSONA', 'persona_id' => $persona['id']]);
        foreach ([$kept['id'], $can['id']] as $parent) {
            $this->postRaw($b, "/v1/cans/$parent/comments", ['content' => '保留规则', 'identity_mode' => 'REAL'], 201);
        }
        DB::table('users')->where('id', $a['id'])->update(['purge_at' => DB::raw('now()')]);
        $this->account->finalizeDue();
        CanDeletionFacade::purge($a['id']);
        self::assertFalse(DB::table('cans')->where('id', $can['id'])->exists());
        self::assertTrue(DB::table('cans')->where('id', $kept['id'])->exists());
        self::assertFalse(DB::table('comments')->where('can_id', $can['id'])->exists());
        self::assertTrue(DB::table('comments')->where('can_id', $kept['id'])->exists());
        $purge = new ChatDeletionFacade($this->safetyFacade());
        $purge->purge($a['id']);
        self::assertTrue(DB::table('messages')->where('conversation_id', $id)->exists());
        DB::table('users')->where('id', $b['id'])->update(['purge_at' => DB::raw('now()')]);
        $this->account->finalizeDue();
        $purge->purge($b['id']);
        self::assertFalse(DB::table('messages')->where('conversation_id', $id)->exists());
    }
}
