<?php

declare(strict_types=1);

namespace app\Modules\Media\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Media\Contract\MediaStorage;
use app\support\UuidV7;
use DomainException;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use support\Log;
use Throwable;
use Webman\RedisQueue\Redis;

final class MediaService
{
    public static function storage(): MediaStorage
    {
        $container = Container::getInstance();
        if (!$container->bound(MediaStorage::class)) {
            throw new BusinessException(ErrorCode::MEDIA_UNAVAILABLE, '媒体存储暂未开放', 503);
        }

        /** @noinspection PhpUnhandledExceptionInspection bound 已校验，make 解析不再失败，异常交全局处理器。 */
        return $container->make(MediaStorage::class);
    }

    public function request(string $user, array $data): array
    {
        $voice = $data['purpose'] === 'CHAT_VOICE';
        if ($voice !== ($data['mime'] === 'audio/mp4') || ($voice && $data['size_bytes'] > 2097152)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '媒体声明不合法', 400);
        }
        $storage = self::storage();
        if (!config('process.consumer_slow.enable')) {
            throw new BusinessException(ErrorCode::MEDIA_UNAVAILABLE, '媒体处理未启用', 503);
        }
        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        $row = DB::transaction(static function () use ($user, $data) {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["media:$user"]);
            $assets = DB::table('media_assets')->where('owner_id', $user);
            $old = (clone $assets)->where('client_upload_id', $data['client_upload_id'])->first();
            if ($old) {
                if ($old->purpose !== $data['purpose'] || $old->mime !== $data['mime'] || $old->size_bytes !== $data['size_bytes']) {
                    throw new BusinessException(ErrorCode::MEDIA_UNAVAILABLE, '重复申请参数不一致', 409);
                }

                return $old;
            }
            $pending = $assets->whereIn('state', ['UPLOADING', 'VERIFYING', 'READY']);
            if ((clone $pending)->count() >= 10 || $pending->sum('size_bytes') + $data['size_bytes'] > 33554432) {
                throw new BusinessException(ErrorCode::MEDIA_UNAVAILABLE, '待处理文件过多', 429);
            }
            $id = UuidV7::generate();
            DB::table('media_assets')->insert($data + [
                'id' => $id, 'owner_id' => $user, 'state' => 'UPLOADING',
                'expires_at' => DB::raw("clock_timestamp() + interval '15 minutes'"),
            ]);

            return DB::table('media_assets')->where('id', $id)->first();
        });
        $ttl = min(300, strtotime($row->expires_at) - time());
        $result = ['media_id' => $row->id, 'state' => $row->state];

        return $row->state === 'UPLOADING' && $ttl > 0
            ? $result + $storage->upload("tmp/$row->id", $row->mime, $row->size_bytes, $ttl) : $result;
    }

    public function status(string $user, string $id, bool $complete = false): array
    {
        if (!Uuid::isValid($id)) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '', 404);
        }
        $query = DB::table('media_assets')->where('owner_id', $user)->where('id', $id);
        if ($complete && (clone $query)->where('state', 'UPLOADING')->whereRaw('expires_at > clock_timestamp()')
            ->update(['state' => 'VERIFYING'])) {
            DB::afterCommit(static fn () => self::enqueue($id));
        }
        $row = $query->first(['id as media_id', 'state', 'width', 'height', 'duration_ms'])
            ?? throw new BusinessException(ErrorCode::NOT_FOUND, '', 404);

        return (array) $row;
    }

    private static function enqueue(string $id): void
    {
        try {
            if (Redis::send('cleanup-low', ['id' => $id]) === false) {
                Log::warning('媒体任务未入队，等待补投');
            }
        } catch (Throwable $e) {
            Log::warning('媒体任务待补投', ['exception' => $e::class]);
        }
    }

    public static function sweep(): void
    {
        if (!config('process.consumer_slow.enable') || !Container::getInstance()->bound(MediaStorage::class)) {
            return;
        }
        DB::table('media_assets')->whereIn('state', ['READY', 'UPLOADING'])
            ->whereRaw('expires_at <= clock_timestamp()')->update(['state' => 'DELETE_PENDING']);
        DB::table('media_assets')->whereIn('state', ['VERIFYING', 'DELETE_PENDING', 'REJECTED'])
            ->whereRaw('(lease_until IS NULL OR lease_until <= clock_timestamp())')
            ->orderBy('expires_at')->limit(200)->pluck('id')->each(static fn ($id) => self::enqueue($id));
    }

    public function process(string $id): void
    {
        $lease = UuidV7::generate();
        $query = DB::table('media_assets')->where('id', $id);
        if (!(clone $query)->whereIn('state', ['VERIFYING', 'DELETE_PENDING', 'REJECTED'])
            ->whereRaw('(lease_until IS NULL OR lease_until <= clock_timestamp())')
            ->update(['lease_id' => $lease, 'lease_until' => DB::raw("clock_timestamp() + interval '2 minutes'")])) {
            return;
        }
        $query->where('lease_id', $lease);
        $row = $query->first();
        $storage = self::storage();
        if ($row->state !== 'VERIFYING') {
            $storage->delete("tmp/$id");
            if ($row->object_key !== null) {
                $storage->delete($row->object_key);
                $storage->delete($row->object_key . '.thumb');
            }
            $query->update(['state' => 'DELETED', 'object_key' => null]);

            return;
        }
        $raw = $storage->read("tmp/$id", $row->size_bytes);
        $key = "clean/$id/$lease";
        try {
            if (strlen($raw) !== $row->size_bytes) {
                throw new DomainException('声明大小不符');
            }
            [$bytes, $meta, $thumb] = MediaProcessor::process($raw, $row->mime);
        } catch (DomainException) {
            $query->update(['state' => 'REJECTED', 'lease_until' => null]);

            return;
        }
        $storage->write($key, $bytes, $row->mime);
        if ($thumb !== null) {
            $storage->write("$key.thumb", $thumb, 'image/jpeg');
        }
        if (!$query->whereRaw('lease_until > clock_timestamp()')->update($meta + [
            'object_key' => $key, 'state' => 'READY', 'expires_at' => DB::raw("clock_timestamp() + interval '1 day'"),
            'lease_until' => null, 'lease_id' => null,
        ])) {
            $storage->delete($key);
            $storage->delete("$key.thumb");
        } else {
            $storage->delete("tmp/$id");
        }
    }
}
