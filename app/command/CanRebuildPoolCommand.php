<?php

namespace app\command;

use app\Modules\Can\Model\Sea;
use app\Modules\Can\Service\CanPool;
use app\Modules\Can\Service\PoolSwapUncertainException;
use support\Container;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * 捞罐池按海分批重建命令（可重跑，幂等）。
 *
 * 用途：池键丢失 / 大面积投影漂移 / 首次部署时的故障恢复入口。
 * 流程：分批累积到临时键（同一 Lua 脚本预检 EXPIRE ACL 并设置 1h TTL，批间修剪）→ 修剪容量上限 →
 * 单次 Lua 原子换入（TYPE 校验 + ZCARD 非空 + 单源 ZUNIONSTORE 复制至 live 并清除目标 TTL，
 * 保留临时键有限 TTL）→ 换入后 resync 近期变更收敛并再次修剪。
 *
 * 三类结果语义（与 CanPool::rebuildSea / 04-can 一致）：
 * - 已确认换入前失败（扫描 / 累积 / 换入脚本明示 'NOT_SWAPPED'）：旧池保留原样，本命令报错退出，可重跑；
 * - 换入结果未确认（换入 EVAL / 空海 DEL 遇异常、false 或未知回执）：输出「换入结果未确认」，不保证旧池状态，本命令报错退出，可重跑；
 * - 已换入后修复失败（resync / 收敛后修剪含返回 false）：池已切换为新池，只记 warning，120 分钟窗口内可由定时维护重试，
 *   命令按成功返回但不承诺池大小已在容量上限内（超窗或持续超限须重跑本命令收敛）。
 *
 * 用法：
 *   php webman can:rebuild-pool                 重建全部情绪海
 *   php webman can:rebuild-pool --sea=1         只重建指定海
 *   php webman can:rebuild-pool --chunk=1000    调整分批大小
 */
#[AsCommand('can:rebuild-pool', '按海分批重建捞罐候选池（幂等，可重跑；确认换入前失败旧池保留，未确认不保旧池）')]
class CanRebuildPoolCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('sea', null, InputOption::VALUE_REQUIRED, '只重建指定海 ID（缺省重建全部海）');
        // 单一来源：与 config/can.php 的 rebuild_chunk 同源，CLI 只是覆盖入口
        $this->addOption('chunk', null, InputOption::VALUE_REQUIRED, '每批处理的罐头数（1~5000），默认取 config/can.php 的 rebuild_chunk', (string) config('can.pool.rebuild_chunk', 500));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $chunk = filter_var($input->getOption('chunk'), FILTER_VALIDATE_INT);
        if ($chunk === false || $chunk < 1 || $chunk > 5000) {
            $output->writeln('<error>chunk 必须为 1~5000 的整数</error>');

            return Command::FAILURE;
        }

        $seaOption = $input->getOption('sea');
        if ($seaOption !== null) {
            $seaId = filter_var($seaOption, FILTER_VALIDATE_INT);
            if ($seaId === false || $seaId < 1 || $seaId > 32767) {
                $output->writeln('<error>sea 必须为合法 SMALLINT 海 ID</error>');

                return Command::FAILURE;
            }
            if (!Sea::query()->whereKey($seaId)->exists()) {
                $output->writeln("<error>情绪海 $seaId 不存在</error>");

                return Command::FAILURE;
            }
            $seaIds = [$seaId];
        } else {
            $seaIds = Sea::query()->orderBy('id')->pluck('id')->all();
            if ($seaIds === []) {
                $output->writeln('<comment>没有已配置的情绪海，无可重建</comment>');

                return Command::SUCCESS;
            }
        }

        $pool = Container::get(CanPool::class);
        foreach ($seaIds as $seaId) {
            try {
                $count = $pool->rebuildSea((int) $seaId, $chunk);
                // 换入/清理已确认完成；后续 resync 修复或修剪若失败只记 warning（不回报到命令，也不承诺池已在容量上限内）
                if ($count === 0) {
                    $output->writeln("<info>sea $seaId: 累积 0 罐头，已清理空海旧池（并发发布经 resync 或 120 分钟窗口内定时维护重试，超窗须重跑本命令）</info>");
                } else {
                    $output->writeln("<info>sea $seaId: 累积 $count 罐头，池已原子换入（正式池无 TTL；换入后修复异常仅记 warning，120 分钟窗口内可重试，超窗或超限重跑本命令）</info>");
                }
            } catch (PoolSwapUncertainException $e) {
                // 服务端未确认：严禁回报「旧池保留」
                $output->writeln("<error>sea $seaId 重建失败（换入结果未确认，不保证旧池状态，可重跑）：" . $e::class . '</error>');

                return Command::FAILURE;
            } catch (Throwable $e) {
                // 仅确认换入之前失败会到这里：live 键未被触碰，旧池保留，可重跑
                $output->writeln("<error>sea $seaId 重建失败（换入前失败，旧池保留，可重跑）：" . $e::class . '</error>');

                return Command::FAILURE;
            }
        }

        return Command::SUCCESS;
    }
}
