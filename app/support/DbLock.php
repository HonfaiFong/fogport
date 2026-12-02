<?php

declare(strict_types=1);

namespace app\support;

use Illuminate\Support\Facades\DB;

/**
 * PostgreSQL 事务级咨询锁原语（全站唯一封装点，纯技术基础设施，不含业务语义）。
 *
 * 必须在 DB::transaction() 事务体内调用：pg_advisory_xact_lock 绑定当前事务，
 * 事务提交或回滚时自动释放，无需显式解锁、进程异常退出也不会死锁。
 * 业务代码严禁散落写 DB::select 执行原生 SQL——需要载体级互斥时一律经本方法收口，
 * 同一 key 的并发事务在此阻塞串行，用于替代进程外分布式锁做跨进程精确一次控制。
 */
final class DbLock
{
    private function __construct()
    {
    }

    /**
     * 对同一 key 串行化当前事务：后到的事务在此阻塞，直到先到者提交或回滚释放锁。
     *
     * 必须在 DB::transaction() 事务体开头调用，锁随事务结束自动释放。
     */
    public static function advisoryXactLock(string $key): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
    }
}
