<?php

declare(strict_types=1);

namespace app\Modules\Chat\Facade;

use app\Modules\Chat\Service\FlashService;
use app\Modules\Identity\Facade\DeletionFacade;
use app\Modules\Media\Facade\MediaFacade;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use Illuminate\Support\Facades\DB;
use support\Container;

final readonly class ChatDeletionFacade
{
    public function __construct(private SafetyFacadeInterface $safety)
    {
    }

    public static function onBlock(array $event): void
    {
        $ids = DB::table('conversation_members as m')->join('conversation_members as p', 'p.conversation_id', '=', 'm.conversation_id')
            ->where('m.user_id', $event['a'])->where('p.user_id', $event['b'])->select('m.conversation_id');
        DB::table('conversations')->whereIn('id', $ids)->whereNotNull('reopen_requested_by')
            ->update(['reopen_requested_by' => null, 'close_version' => DB::raw('close_version + 1')]);
        $flash = DB::table('flash_requests')->whereIn('conversation_id', $ids)->first();
        if ($flash) {
            Container::get(FlashService::class)->inspect($flash->conversation_id, true);
        }
    }

    public function purge(string $userId): void
    {
        DB::table('conversation_members as mine')->join('conversation_members as peer', 'mine.conversation_id', '=', 'peer.conversation_id')
            ->where('mine.user_id', $userId)->where('peer.user_id', '!=', $userId)
            ->select(['mine.conversation_id', 'peer.user_id'])
            ->chunkById(100, function ($rows) use ($userId) {
                $gone = array_flip(DeletionFacade::finalized($rows->pluck('user_id')->all()));
                foreach ($rows as $row) {
                    if (isset($gone[$row->user_id])) {
                        DB::transaction(function () use ($row, $userId) {
                            $this->safety->lockUserPair($userId, $row->user_id);
                            self::erase($row->conversation_id);
                        });
                    }
                }
            }, 'mine.conversation_id', 'conversation_id');
    }

    public static function erase(string $id): void
    {
        MediaFacade::release('CHAT_IMAGE', $id);
        MediaFacade::release('CHAT_VOICE', $id);
        DB::table('messages')->where('conversation_id', $id)->delete();
        DB::table('conversation_members')->where('conversation_id', $id)->delete();
        DB::table('conversations')->where('id', $id)->delete();
    }
}
