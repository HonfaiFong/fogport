<?php

namespace app\command;

use app\Modules\Can\Model\Sea;
use app\Modules\Can\Service\CanPool;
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
 * 流程：分批累积到临时键（批间修剪）→ 修剪容量上限 → 单次 Lua 原子 RENAME+PERSIST 换入 live 键
 * → 换入后 resync 近期变更收敛并再次修剪。
 *
 * 两段式异常语义（与 CanPool::rebuildSea 一致）：
 * - 换入之前失败（扫描 / 累积 / 换入本身）：旧池保留原样，本命令报错退出，可重跑；
 * - 换入之后修复失败（resync / 收敛后修剪）：池已切换为新池，只记 warning 由每小时定时恢复收敛，
 *   命令按成功返回（可重跑进一步收敛）。
 *
 * 用法：
 *   php webman can:rebuild-pool                 重建全部情绪海
 *   php webman can:rebuild-pool --sea=1         只重建指定海
 *   php webman can:rebuild-pool --chunk=1000    调整分批大小
 */
#[AsCommand('can:rebuild-pool', '按海分批重建捞罐候选池（幂等，可重跑；换入前失败旧池保留）')]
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
                // 换入已原子完成；换入后的 resync 修复若失败只记 warning（不回报到命令），由定时恢复收敛
                $output->writeln("<info>sea $seaId: 累积 $count 罐头，池已原子换入（PERSIST 永久化，容量上限内）</info>");
            } catch (Throwable $e) {
                // 仅换入之前失败会到这里：live 键全程未被触碰，旧池保留，可重跑
                $output->writeln("<error>sea $seaId 重建失败（换入前失败，旧池保留，可重跑）：" . $e::class . '</error>');

                return Command::FAILURE;
            }
        }

        return Command::SUCCESS;
    }
}
