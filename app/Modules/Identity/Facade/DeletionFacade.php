<?php

declare(strict_types=1);

namespace app\Modules\Identity\Facade;

use app\Modules\Identity\Model\AccountDeletion;
use app\Modules\Identity\Model\User;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use support\Log;
use Throwable;

final class DeletionFacade
{
    /** 仅接收经运营核实的旧注销 UUID，不从缺失用户推测注销。 */
    public static function recordHistorical(string $id): bool
    {
        if (!Uuid::isValid($id) || strlen($id) !== 36 || User::query()->whereKey($id)->exists()) {
            throw new InvalidArgumentException('需要已核实且不再存在的原账号 UUID');
        }

        return AccountDeletion::query()->insertOrIgnore(['user_id' => $id]) === 1;
    }

    public static function pending(): array
    {
        return AccountDeletion::query()->whereNull('completed_at')->whereRaw('retry_at <= CURRENT_TIMESTAMP')
            ->orderBy('retry_at')->orderBy('user_id')->limit(50)->pluck('user_id')->all();
    }

    public static function finalized(array $ids): array
    {
        return AccountDeletion::query()->whereKey($ids)->pluck('user_id')->all();
    }

    public static function complete(string $id): void
    {
        AccountDeletion::query()->whereKey($id)->update(['completed_at' => CarbonImmutable::now()->toIso8601String()]);
    }

    public static function retry(string $id, Throwable $error, bool $beforeDeletion = false): void
    {
        $query = $beforeDeletion
            ? User::query()->whereKey($id)->whereRaw('purge_at <= CURRENT_TIMESTAMP')
            : AccountDeletion::query()->whereKey($id)->whereNull('completed_at');
        $prefix = $beforeDeletion ? 'purge_' : '';
        $attempts = (int) $query->value($prefix . 'attempts') + 1;
        $query->increment($prefix . 'attempts', 1, [
            $prefix . 'retry_at' => CarbonImmutable::now()->addMinutes(min(60, 2 ** min(6, $attempts)))->toIso8601String(),
        ]);
        Log::error('注销清理待重试', ['user_id' => $id, 'attempts' => $attempts, 'exception' => $error::class]);
    }
}
