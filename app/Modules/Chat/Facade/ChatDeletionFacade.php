<?php

declare(strict_types=1);

namespace app\Modules\Chat\Facade;

use app\Modules\Chat\Model\Conversation;
use app\Modules\Chat\Model\ConversationMember;
use app\Modules\Chat\Model\FlashRequest;
use app\Modules\Chat\Model\Message;
use app\Modules\Chat\Service\FlashService;
use app\Modules\Identity\Facade\DeletionFacade;
use app\Modules\Media\Facade\MediaFacade;
use app\Modules\Safety\Facade\BlockHistory;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use support\Container;

final readonly class ChatDeletionFacade
{
    public function __construct(private SafetyFacadeInterface $safety)
    {
    }

    public static function onBlock(array $event): void
    {
        $revision = BlockHistory::current($event['a'], $event['b']);
        $ids = ConversationMember::query()->from('conversation_members as m')->join('conversation_members as p', 'p.conversation_id', '=', 'm.conversation_id')
            ->where('m.user_id', $event['a'])->where('p.user_id', $event['b'])->select('m.conversation_id');
        Conversation::query()->whereIn('id', $ids)->whereNotNull('reopen_requested_by')
            ->whereRaw('reopen_revision IS DISTINCT FROM ?', [$revision])
            ->update(['reopen_requested_by' => null, 'reopen_revision' => null, 'close_version' => new Expression('close_version + 1')]);
        $flash = FlashRequest::query()->whereIn('conversation_id', $ids)->first();
        if ($flash) {
            Container::get(FlashService::class)->inspect($flash->conversation_id);
        }
    }

    public function purge(string $userId): void
    {
        ConversationMember::query()->from('conversation_members as mine')->join('conversation_members as peer', 'mine.conversation_id', '=', 'peer.conversation_id')
            ->where('mine.user_id', $userId)->where('peer.user_id', '!=', $userId)
            ->select(['mine.conversation_id', 'peer.user_id'])
            ->chunkById(100, function ($rows) use ($userId) {
                $gone = array_flip(DeletionFacade::finalized($rows->pluck('user_id')->all()));
                foreach ($rows as $row) {
                    if (isset($gone[$row->user_id])) {
                        DB::transaction(function () use ($row, $userId) {
                            $this->safety->lockUserPair($userId, $row->user_id);
                            FlashRequest::query()->where('conversation_id', $row->conversation_id)
                                ->update(['state' => 'ENDED', 'conversation_id' => null]);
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
        Message::query()->where('conversation_id', $id)->delete();
        ConversationMember::query()->where('conversation_id', $id)->delete();
        Conversation::query()->where('id', $id)->delete();
    }
}
