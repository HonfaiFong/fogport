<?php

declare(strict_types=1);

namespace app\Modules\Notification\Controller;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Notification\Model\Announcement;
use app\Modules\Notification\Model\AnnouncementRead;
use app\support\ApiResponse;
use app\support\Http\Validator;
use Illuminate\Database\Eloquent\Builder;
use JsonException;
use Ramsey\Uuid\Uuid;
use support\Request;
use support\Response;

final class AnnouncementController
{
    private static function active(): Builder
    {
        return Announcement::query()->whereRaw('published_at <= CURRENT_TIMESTAMP AND expires_at > CURRENT_TIMESTAMP');
    }

    /** @throws JsonException */
    public function index(Request $request): Response
    {
        $user = $request->requireIdentity()['user_id'];
        $rows = self::active()->leftJoin('announcement_reads as r', static fn ($join) => $join
            ->on('r.announcement_id', '=', 'announcements.id')->where('r.user_id', '=', $user))
            ->orderByDesc('published_at')->orderByDesc('id')
            ->select(['id', 'title', 'content', 'published_at', 'expires_at'])
            ->selectRaw('r.read_at IS NOT NULL AS is_read')->get();

        return ApiResponse::ok($request, ['items' => $rows->all(), 'unread' => $rows->where('is_read', false)->count()]);
    }

    public function read(Request $request, string $id): Response
    {
        Validator::validateJson($request, []);
        if (!Uuid::isValid($id) || !self::active()->where('id', $id)->exists()) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '', 404);
        }
        AnnouncementRead::query()->insertOrIgnore(['announcement_id' => $id, 'user_id' => $request->requireIdentity()['user_id']]);

        return ApiResponse::noContent($request);
    }
}
