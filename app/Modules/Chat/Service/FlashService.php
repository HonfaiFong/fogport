<?php

declare(strict_types=1);

namespace app\Modules\Chat\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Chat\Facade\ChatDeletionFacade;
use app\Modules\Chat\Model\Conversation;
use app\Modules\Chat\Model\ConversationMember;
use app\Modules\Chat\Model\FlashRequest;
use app\Modules\Identity\Facade\FlashIdentity;
use app\Modules\Identity\Facade\IdentityFacadeInterface;
use app\Modules\Safety\Facade\BlockHistory;
use app\Modules\Safety\Facade\SafetyFacadeInterface;
use app\support\Realtime\Presence;
use app\support\UuidV7;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use support\Log;
use Throwable;

final readonly class FlashService
{
    public function __construct(
        private SafetyFacadeInterface $safety,
        private ChatRealtimeService $realtime,
        private IdentityFacadeInterface $identity,
    ) {
    }

    private static function unavailable(): never
    {
        throw new BusinessException(ErrorCode::CONVERSATION_NOT_FOUND, '闪聊不存在或已结束', 404);
    }

    private static function requireOnline(array $actor, string $socket): void
    {
        if (!Presence::online($actor['user_id'], $actor['sid'], $socket)) {
            throw new BusinessException(ErrorCode::FORBIDDEN, '请先订阅本人实时频道', 403);
        }
    }

    public function join(array $actor, array $data): array
    {
        $user = $actor['user_id'];
        self::requireOnline($actor, $data['socket_id']);
        $previous = FlashRequest::query()->where('user_id', $user)->where('state', 'MATCHED')->value('conversation_id');
        if ($previous) {
            $this->inspect($previous);
        }
        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        $id = DB::transaction(static function () use ($actor, $data, $user) {
            if (!FlashIdentity::eligible([$user => $actor['sid']], true)) {
                throw new BusinessException(ErrorCode::FORBIDDEN, '', 403);
            }
            $requests = FlashRequest::query()->where('user_id', $user);
            (clone $requests)->where('state', 'WAITING')->whereRaw('expires_at <= clock_timestamp()')->update(['state' => 'EXPIRED']);
            $existing = (clone $requests)->where('client_request_id', $data['client_request_id'])->first();
            if ($existing && $existing->tag === $data['tag']) {
                return $existing->id;
            }
            if ($existing || $requests->whereIn('state', ['WAITING', 'MATCHED'])->exists()) {
                throw new BusinessException(ErrorCode::SEQ_CONFLICT, '已有闪聊请求', 409);
            }
            $id = UuidV7::generate();
            FlashRequest::query()->insert([
                'id' => $id, 'user_id' => $user, 'sid' => $actor['sid'], 'socket_id' => $data['socket_id'],
                'tag' => $data['tag'], 'client_request_id' => $data['client_request_id'], 'state' => 'WAITING',
            ]);

            return $id;
        });

        $row = self::owned($user, $id);
        if ($row->state === 'WAITING') {
            $this->match($row);
        }

        return $this->status($user, $id);
    }

    private static function owned(string $user, string $id): FlashRequest
    {
        if (!Uuid::isValid($id)) {
            self::unavailable();
        }

        return FlashRequest::query()->where('id', $id)->where('user_id', $user)->first() ?? self::unavailable();
    }

    public function status(string $user, string $id): array
    {
        $row = self::owned($user, $id);
        if ($row->state === 'WAITING' && CarbonImmutable::parse($row->expires_at)->isPast()) {
            $row->state = 'EXPIRED';
        } elseif ($row->state === 'MATCHED' && !self::alive($row->conversation_id)) {
            $row->state = 'ENDED';
            $row->conversation_id = null;
        }

        $peer = null;
        if ($row->conversation_id) {
            $peerId = FlashRequest::query()->where('conversation_id', $row->conversation_id)->where('user_id', '!=', $user)->value('user_id');
            if (!$peerId || $this->safety->isMutuallyBlocked($user, $peerId)) {
                self::unavailable();
            }
            $peer = $this->identity->renderConversationPeersBatch([['user_id' => $peerId, 'revealed' => true, 'persona_id' => null]])[0];
        }

        return ['peer' => $peer, 'request_id' => $row->id, 'state' => $row->state, 'conversation_id' => $row->conversation_id,
            'expires_at' => $row->state === 'WAITING' ? $row->expires_at : null];
    }

    public function cancel(string $user, string $id): array
    {
        $row = self::owned($user, $id);
        FlashRequest::query()->where('id', $row->id)->where('state', 'WAITING')
            ->update(['state' => new Expression("CASE WHEN expires_at <= clock_timestamp() THEN 'EXPIRED' ELSE 'CANCELLED' END")]);

        return $this->status($user, $id);
    }

    public function leave(string $user, string $id): array
    {
        $row = self::owned($user, $id);
        if ($row->state === 'WAITING') {
            $this->cancel($user, $id);
            $row = self::owned($user, $id);
        }
        if ($row->conversation_id) {
            $this->inspect($row->conversation_id, true);
        }

        return $this->status($user, $id);
    }

    public function reconnect(array $actor, string $id, string $socket): array
    {
        self::requireOnline($actor, $socket);
        $row = self::owned($actor['user_id'], $id);
        if ($row->sid !== $actor['sid'] || !$row->conversation_id) {
            self::unavailable();
        }
        $this->inspect($row->conversation_id, false, $row->id, $socket);

        return $this->status($row->user_id, $id);
    }

    private function match(FlashRequest $a): void
    {
        $expired = FlashRequest::query()->where('id', $a->id)->where('state', 'WAITING')
            ->whereRaw('expires_at <= clock_timestamp()')->update(['state' => 'EXPIRED']);
        if ($expired || !Presence::online($a->user_id, $a->sid, $a->socket_id)) {
            return;
        }
        $candidates = FlashRequest::query()->where('tag', $a->tag)->where('state', 'WAITING')
            ->where('user_id', '!=', $a->user_id)->whereRaw('expires_at > clock_timestamp()')
            ->orderBy('check_at')->orderBy('created_at')->orderBy('id')->limit(100)->get();
        foreach ($candidates as $b) {
            if (!Presence::online($b->user_id, $b->sid, $b->socket_id)) {
                continue;
            }
            $sessions = [$a->user_id => $a->sid, $b->user_id => $b->sid];
            ksort($sessions);
            /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
            $matched = DB::transaction(function () use ($a, $b, $sessions) {
                $this->safety->lockUserPair($a->user_id, $b->user_id);
                if ($this->safety->isMutuallyBlocked($a->user_id, $b->user_id) || !FlashIdentity::eligible($sessions, true)) {
                    return false;
                }
                $pair = FlashRequest::query()->whereIn('id', [$a->id, $b->id])->where('state', 'WAITING');
                if ((clone $pair)->orderBy('id')->lockForUpdate()->get()->count() !== 2
                    || (clone $pair)->whereRaw('expires_at <= clock_timestamp()')->exists()) {
                    return false;
                }
                $id = UuidV7::generate();
                $source = UuidV7::generate();
                $now = CarbonImmutable::now();
                Conversation::query()->create([
                    'id' => $id, 'source_type' => 'FLASH_MATCH', 'source_id' => $source,
                    'pair_key' => "FLASH_MATCH:$source:" . implode('|', array_keys($sessions)),
                    'last_seq' => 0, 'last_msg_at' => $now, 'created_at' => $now,
                ]);
                foreach (array_keys($sessions) as $user) {
                    ConversationMember::query()->create([
                        'conversation_id' => $id, 'user_id' => $user, 'initial_mode' => 'REAL',
                        'identity_revealed' => true, 'revealed_at' => $now, 'last_read_seq' => 0,
                    ]);
                }
                $pair->update(['state' => 'MATCHED', 'conversation_id' => $id,
                    'block_revision' => BlockHistory::current(...array_keys($sessions)), 'check_at' => new Expression('clock_timestamp()')]);
                $this->notify([$a->id, $b->id]);

                return true;
            });
            if ($matched) {
                return;
            }
        }
    }

    private function notify(array $requests): void
    {
        foreach ($requests as $id) {
            $this->realtime->dispatch('FLASH_SYNC_REQUIRED', $id);
        }
    }

    public static function alive(string $id, bool $checkPresence = true): bool
    {
        $pair = FlashRequest::query()->where('conversation_id', $id)->orderBy('user_id')->get();
        if ($pair->count() !== 2 || self::expired($id)
            || $pair[0]->block_revision !== BlockHistory::current($pair[0]->user_id, $pair[1]->user_id)
            || !FlashIdentity::eligible($pair->pluck('sid', 'user_id')->all())) {
            return false;
        }
        if ($checkPresence) {
            foreach ($pair as $row) {
                if (Presence::disconnectedAt($row->user_id, $row->sid, $row->socket_id)?->addSeconds(60)->isPast()) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function expired(string $id): bool
    {
        return !Conversation::query()->whereKey($id)->scopes(['liveFlash' => [$id]])->exists();
    }

    public function inspect(string $id, bool $leave = false, ?string $request = null, ?string $socket = null): void
    {
        $pair = FlashRequest::query()->where('conversation_id', $id)->orderBy('user_id')->get();
        if ($pair->count() !== 2) {
            return;
        }
        $offline = [];
        foreach ($pair as $r) {
            if (!$leave && !$r->disconnect_at && ($at = Presence::disconnectedAt($r->user_id, $r->sid, $r->socket_id))) {
                $offline[] = [$r, $at];
            }
        }
        /** @noinspection PhpUnhandledExceptionInspection 事务自动回滚后，异常交给全局异常处理器。 */
        DB::transaction(function () use ($pair, $offline, $id, $leave, $request, $socket) {
            $users = $pair->pluck('user_id')->all();
            $this->safety->lockUserPair(...$users);
            $rows = FlashRequest::query()->where('conversation_id', $id);
            if (!(clone $rows)->exists()) {
                return;
            }
            foreach ($offline as [$r, $at]) {
                (clone $rows)->where('id', $r->id)->where('socket_id', $r->socket_id)->whereNull('disconnect_at')
                    ->update(['disconnect_at' => $at->format('Y-m-d H:i:s.uP')]);
            }
            if ($leave || $pair[0]->block_revision !== BlockHistory::current(...$users) || self::expired($id) || $this->safety->isMutuallyBlocked(...$users)
                || !FlashIdentity::eligible($pair->pluck('sid', 'user_id')->all())) {
                $rows->update(['state' => 'ENDED', 'conversation_id' => null]);
                ChatDeletionFacade::erase($id);
                $this->notify($pair->pluck('id')->all());

                return;
            }
            (clone $rows)->update(['check_at' => new Expression("least(clock_timestamp() + interval '15 seconds', disconnect_at + interval '60 seconds')")]);
            if ($request !== null) {
                $rows->where('id', $request)->update(['socket_id' => $socket, 'disconnect_at' => null]);
            }
        });
    }

    public function sweep(): void
    {
        FlashRequest::query()->where('state', 'WAITING')->whereRaw('expires_at <= clock_timestamp()')->update(['state' => 'EXPIRED']);
        FlashRequest::query()->whereIn('state', ['CANCELLED', 'EXPIRED', 'ENDED'])
            ->whereRaw("created_at < CURRENT_TIMESTAMP - interval '7 days'")->delete();
        $due = FlashRequest::query()->whereRaw('check_at <= CURRENT_TIMESTAMP')->orderBy('check_at')->orderBy('id');
        $ids = (clone $due)->where('state', 'MATCHED')->limit(200)->pluck('conversation_id')->unique();
        foreach ($ids as $id) {
            try {
                $this->inspect($id);
            } catch (Throwable $e) {
                FlashRequest::query()->where('conversation_id', $id)->update(['check_at' => new Expression("now() + interval '5 seconds'")]);
                Log::warning('闪聊检查失败', ['exception' => $e::class]);
            }
        }
        foreach ($due->where('state', 'WAITING')->limit(20)->get() as $row) {
            if (FlashRequest::query()->whereKey($row->id)->where('state', 'WAITING')
                ->update(['check_at' => new Expression("now() + interval '5 seconds'")])) {
                $this->match($row);
            }
        }
    }
}
