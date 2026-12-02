<?php

declare(strict_types=1);

namespace app\Modules\Identity\Service;

use app\exception\BusinessException;
use app\exception\ErrorCode;
use app\Modules\Identity\Model\Persona;
use app\Modules\Identity\Model\User;
use app\Modules\Identity\Presenter\PersonaPresenter;
use app\support\UuidV7;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

final readonly class PersonaService
{
    public function __construct(private int $maxCount)
    {
    }

    /** @return list<array> */
    public function listForUser(string $userId): array
    {
        return Persona::query()->ownedBy($userId)->active()->permanent()->oldest()->orderBy('id')
            ->get()->map(PersonaPresenter::render(...))->all();
    }

    public function create(string $userId, string $aliasName, ?string $avatarCode, ?string $moodTag, bool $isEphemeral = false): array
    {
        $aliasName = self::aliasName($aliasName);

        /** @noinspection PhpUnhandledExceptionInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。 */
        return DB::transaction(function () use ($userId, $aliasName, $avatarCode, $moodTag, $isEphemeral): array {
            self::lockUser($userId);
            if (!$isEphemeral && Persona::query()->ownedBy($userId)->active()->permanent()->count() >= $this->maxCount) {
                throw new BusinessException(ErrorCode::PERSONA_LIMIT_EXCEEDED, '已达到常驻分身数量上限', 400);
            }

            return PersonaPresenter::render(Persona::query()->create([
                'id' => UuidV7::generate(),
                'user_id' => $userId,
                'alias_name' => $aliasName,
                'avatar_code' => $avatarCode,
                'mood_tag' => $moodTag,
                'is_ephemeral' => $isEphemeral,
            ]));
        });
    }

    /**
     * @param array{alias_name?: string, avatar_code?: ?string, mood_tag?: ?string} $patch
     * @noinspection PhpDocMissingThrowsInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。
     */
    public function update(string $userId, string $personaId, array $patch): array
    {
        $query = self::owned($userId, $personaId);
        if (array_key_exists('alias_name', $patch)) {
            $patch['alias_name'] = self::aliasName($patch['alias_name']);
        }

        /** @noinspection PhpUnhandledExceptionInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。 */
        return DB::transaction(static function () use ($userId, $query, $patch): array {
            self::lockUser($userId);
            $persona = $query->first() ?? self::notFound();
            $persona->fill(Arr::only($patch, ['alias_name', 'avatar_code', 'mood_tag']))->save();

            return PersonaPresenter::render($persona);
        });
    }

    public function delete(string $userId, string $personaId): void
    {
        $query = self::owned($userId, $personaId);

        /** @noinspection PhpUnhandledExceptionInspection Illuminate 事务会回滚并向全局异常处理器传播底层异常。 */
        DB::transaction(static function () use ($userId, $query): void {
            self::lockUser($userId);
            if ($query->update(['is_deleted' => true]) !== 1) {
                self::notFound();
            }
        });
    }

    public function assertOwned(string $userId, string $personaId): void
    {
        if (!self::owned($userId, $personaId)->exists()) {
            self::notFound();
        }
    }

    private static function aliasName(string $value): string
    {
        $name = preg_replace('/^[\p{Z}\x09-\x0D]+|[\p{Z}\x09-\x0D]+$/u', '', $value);
        if ($name === null || mb_strlen($name, 'UTF-8') > 32
            || !preg_match('/[^\p{Z}\p{C}\p{M}]/u', $name) || preg_match('/\p{Cc}/u', $name)) {
            throw new BusinessException(ErrorCode::INVALID_PARAM, '昵称需为 1-32 个可见字符', 400);
        }

        return $name;
    }

    /** @return Builder<Persona> */
    private static function owned(string $userId, string $personaId): Builder
    {
        if (strlen($personaId) !== 36 || !Uuid::isValid($personaId)) {
            self::notFound();
        }

        return Persona::query()->ownedBy($userId)->active()->whereKey($personaId);
    }

    private static function notFound(): never
    {
        throw new BusinessException(ErrorCode::PERSONA_NOT_FOUND, '分身不存在', 404);
    }

    private static function lockUser(string $userId): void
    {
        $user = User::query()->whereKey($userId)->lockForUpdate()->first()
            ?? throw new BusinessException(ErrorCode::UNAUTHORIZED, '', 401);
        $user->assertNotBanned();
    }
}
