<?php

declare(strict_types=1);

namespace app\Modules\Media\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Media\Contract\MediaStorage;
use app\Modules\Media\Model\MediaAsset;
use app\Modules\Media\Model\MediaCleanup;
use app\support\DbLock;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Container\Container;
use Illuminate\Database\Query\Expression;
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

    public static function requireEnabled(string $purpose): void
    {
        if (!config("media.$purpose")) {
            throw new BusinessException(ErrorCode::MEDIA_UNAVAILABLE, '该媒体用途暂未开放', 503);
        }
    }

    public function request(string $user, array $data): array
    {
        self::requireEnabled($data['purpose']);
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
            DbLock::advisoryXactLock("media:$user");
            $assets = MediaAsset::query()->where('owner_id', $user);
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
            MediaAsset::query()->insert($data + [
                'id' => $id, 'owner_id' => $user, 'state' => 'UPLOADING',
                'expires_at' => new Expression("clock_timestamp() + interval '15 minutes'"),
            ]);

            return MediaAsset::query()->where('id', $id)->first();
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
        $query = MediaAsset::query()->where('owner_id', $user)->where('id', $id);
        if ($complete && ($purpose = (clone $query)->where('state', 'UPLOADING')->value('purpose'))) {
            self::requireEnabled($purpose);
        }
        if ($complete && (clone $query)->where('state', 'UPLOADING')->whereRaw('expires_at > clock_timestamp()')
            ->update(['state' => 'VERIFYING'])) {
            DB::afterCommit(static fn () => self::enqueue(['id' => $id]));
        }
        $row = $query->first(['id as media_id', 'state', 'width', 'height', 'duration_ms'])
            ?? throw new BusinessException(ErrorCode::NOT_FOUND, '', 404);

        return $row->toArray();
    }

    private static function enqueue(array $task): void
    {
        try {
            if (Redis::send('cleanup-low', $task) === false) {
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
        MediaCleanup::query()->whereRaw('due_at <= CURRENT_TIMESTAMP')->orderBy('due_at')->limit(200)
            ->pluck('object_key')->each(static fn ($key) => self::enqueue(['cleanup_key' => $key]));
        MediaAsset::query()->whereIn('state', ['READY', 'UPLOADING'])
            ->whereRaw('expires_at <= clock_timestamp()')->update(['state' => 'DELETE_PENDING']);
        MediaAsset::query()->whereIn('state', ['VERIFYING', 'DELETE_PENDING', 'REJECTED'])
            ->whereRaw('(lease_until IS NULL OR lease_until <= clock_timestamp())')
            ->orderBy('expires_at')->limit(200)->pluck('id')->each(static fn ($id) => self::enqueue(['id' => $id]));
    }

    /** 只处理数据库已登记且到期的对象。失败时保留记录并让出队首。 */
    public function cleanup(string $key): void
    {
        $pending = MediaCleanup::query()->whereKey($key);
        if (!(clone $pending)->whereRaw('due_at <= CURRENT_TIMESTAMP')
            ->update(['due_at' => new Expression("now() + interval '10 minutes'")])) {
            return;
        }
        self::storage()->delete($key);
        $pending->delete();
    }

    public function process(string $id): void
    {
        $lease = UuidV7::generate();
        $query = MediaAsset::query()->whereKey($id);
        if (!(clone $query)->whereIn('state', ['VERIFYING', 'DELETE_PENDING', 'REJECTED'])
            ->whereRaw('(lease_until IS NULL OR lease_until <= clock_timestamp())')
            ->update(['lease_id' => $lease, 'lease_until' => new Expression("clock_timestamp() + interval '2 minutes'"),
                'attempts' => new Expression('attempts + 1')])) {
            return;
        }
        $query->where('lease_id', $lease);
        $row = $query->first();
        if (!$row) {
            return;
        }
        if ($row->state === 'VERIFYING' && $row->attempts > 5) {
            $query->update(['state' => 'REJECTED', 'lease_until' => null, 'failure_reason' => 'LEASE_EXHAUSTED']);

            return;
        }
        try {
            $storage = self::storage();
            if ($row->state !== 'VERIFYING') {
                $storage->delete("tmp/$id");
                if ($row->object_key !== null) {
                    $storage->delete($row->object_key);
                    if ($row->purpose !== 'CHAT_VOICE') {
                        $storage->delete($row->object_key . '.thumb');
                    }
                }
                $query->update(['state' => 'DELETED', 'object_key' => null, 'lease_until' => null, 'lease_id' => null]);

                return;
            }
            // 上传签名可能被再次使用。到期后再清一次临时对象。
            MediaCleanup::query()->insertOrIgnore(['object_key' => "tmp/$id",
                'due_at' => CarbonImmutable::parse($row->expires_at)->addMinutes(2)->toIso8601String()]);
            $raw = $storage->read("tmp/$id", $row->size_bytes);
            try {
                if (strlen($raw) !== $row->size_bytes) {
                    throw new DomainException('声明大小不符');
                }
                [$bytes, $meta, $thumb] = MediaProcessor::process($raw, $row->mime);
            } catch (DomainException) {
                $query->update(['state' => 'REJECTED', 'lease_until' => null, 'failure_reason' => 'INVALID_CONTENT']);

                return;
            }
            $key = "clean/$id/$lease";
            $keys = $thumb === null ? [$key] : [$key, "$key.thumb"];
            // 写对象前登记本次租约的独立路径，只有成功发布才撤销清理。
            MediaCleanup::query()->insert(array_map(static fn ($path) => [
                'object_key' => $path, 'due_at' => new Expression("clock_timestamp() + interval '10 minutes'"),
            ], $keys));
            $storage->write($key, $bytes, $row->mime);
            if ($thumb !== null) {
                $storage->write("$key.thumb", $thumb, 'image/jpeg');
            }
            DB::transaction(static function () use ($query, $meta, $key, $keys) {
                if ($query->whereRaw('lease_until > clock_timestamp()')->update($meta + [
                    'object_key' => $key, 'state' => 'READY', 'expires_at' => new Expression("clock_timestamp() + interval '1 day'"),
                    'lease_until' => null, 'lease_id' => null, 'failure_reason' => null, 'attempts' => 0,
                ])) {
                    MediaCleanup::query()->whereKey($keys)->delete();
                }
            });
        } catch (Throwable $e) {
            $failed = $row->state === 'VERIFYING' && $row->attempts >= 5;
            $query->update(['state' => $failed ? 'REJECTED' : $row->state, 'failure_reason' => 'PROCESSING_ERROR',
                'lease_until' => $failed ? null : new Expression("now() + interval '2 minutes'")]);
            Log::error('媒体任务失败', ['id' => $id, 'attempts' => $row->attempts, 'exception' => $e::class]);
        }
    }
}
