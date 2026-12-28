<?php

declare(strict_types=1);

namespace app\Modules\Media\Facade;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Media\Model\MediaAsset;
use app\Modules\Media\Service\MediaService;
use Ramsey\Uuid\Uuid;

final class MediaFacade
{
    /** 必须在业务写入事务中调用。 */
    public static function bind(string $owner, string $purpose, string $id, string $resource): array
    {
        MediaService::requireEnabled($purpose);
        $row = MediaAsset::query()->where('id', $id)->where('owner_id', $owner)
            ->where('purpose', $purpose)->where('state', 'READY')->lockForUpdate()->first();
        if (!$row || !MediaAsset::query()->where('id', $id)->whereRaw('expires_at > clock_timestamp()')
            ->update(['state' => 'BOUND', 'resource_id' => $resource])) {
            throw new BusinessException(ErrorCode::MEDIA_UNAVAILABLE, '媒体未就绪或已失效', 409);
        }

        return ['media_id' => $row->id] + ($purpose === 'CHAT_VOICE'
            ? ['duration_ms' => $row->duration_ms]
            : ['width' => $row->width, 'height' => $row->height]);
    }

    public static function access(string $id, string $purpose, string $resource): array
    {
        if (!Uuid::isValid($id)) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '', 404);
        }
        $key = MediaAsset::query()->where('id', $id)->where('purpose', $purpose)
            ->where('resource_id', $resource)->where('state', 'BOUND')->value('object_key');
        if (!$key) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '', 404);
        }
        $storage = MediaService::storage();

        return ['url' => $storage->url($key, 60), 'expires_in' => 60]
            + ($purpose === 'CHAT_VOICE' ? [] : ['thumbnail_url' => $storage->url("$key.thumb", 60)]);
    }

    public static function release(string $purpose, string $resource, ?string $id = null): void
    {
        MediaAsset::query()->where('resource_id', $resource)->where('purpose', $purpose)
            ->where('state', 'BOUND')->when($id !== null, fn ($q) => $q->where('id', $id))
            ->update(['state' => 'DELETE_PENDING', 'resource_id' => null]);
    }
}
