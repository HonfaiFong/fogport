<?php

declare(strict_types=1);

namespace app\command;

use app\Modules\Identity\Facade\DeletionFacade;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'identity:confirm-historical-deletion', description: '登记经核实的旧注销账号，触发不可逆的内容清理')]
final class ConfirmHistoricalDeletionCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('uuid', InputArgument::REQUIRED)
            ->addOption('confirmed', null, InputOption::VALUE_NONE, '已核对历史注销证据并确认清理');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$input->getOption('confirmed')) {
            $output->writeln('未登记。核实原账号注销记录并确认不可逆清理后再传 --confirmed。');

            return self::INVALID;
        }
        $output->writeln(DeletionFacade::recordHistorical($input->getArgument('uuid')) ? '已登记' : '已存在');

        return self::SUCCESS;
    }
}
