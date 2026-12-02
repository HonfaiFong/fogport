<?php

namespace app\Modules\Identity\Service;

use Illuminate\Redis\Connections\Connection;

final class SessionCleanupService
{
    private const string LOCK_KEY = 'cron:lock:prune_sessions';
    private const int LOCK_TTL = 600;

    // 生产默认参数；测试可经 $config 覆盖小批量以便观察多批次
    private const int BATCH_SIZE = 1000;
    private const int REVOKED_RETENTION_DAYS = 7;
    private const int EXPIRED_RETENTION_DAYS = 1;
    private const int MAX_BATCHES = 50;

    private const string RELEASE_LOCK = <<<'LUA'
        if redis.call('GET', KEYS[1]) == ARGV[1] then
            return redis.call('DEL', KEYS[1])
        end
        return 0
        LUA;

    /** @param array $config 可选覆盖：batch_size、revoked_retention_days、expired_retention_days、max_batches */
    public static function run(Connection $redis, array $config = []): int
    {
        $token = bin2hex(random_bytes(16));
        if (!$redis->set(self::LOCK_KEY, $token, 'EX', self::LOCK_TTL, 'NX')) {
            return 0;
        }

        try {
            return TokenService::pruneStaleSessions(
                $config['batch_size'] ?? self::BATCH_SIZE,
                $config['revoked_retention_days'] ?? self::REVOKED_RETENTION_DAYS,
                $config['expired_retention_days'] ?? self::EXPIRED_RETENTION_DAYS,
                $config['max_batches'] ?? self::MAX_BATCHES,
            );
        } finally {
            $redis->eval(self::RELEASE_LOCK, 1, self::LOCK_KEY, $token);
        }
    }
}
