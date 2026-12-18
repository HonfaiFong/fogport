<?php

declare(strict_types=1);

namespace app\command;

use app\Modules\Notification\Facade\InboxFacade;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'announcement:publish', description: '发布全员公告，参数依次为标题、正文、有效天数')]
final class PublishAnnouncementCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('title', InputArgument::REQUIRED)
            ->addArgument('content', InputArgument::REQUIRED)
            ->addArgument('days', InputArgument::REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $title = trim($input->getArgument('title'));
        $content = trim($input->getArgument('content'));
        $days = filter_var($input->getArgument('days'), FILTER_VALIDATE_INT);
        if ($title === '' || $content === '' || mb_strlen($title) > 100 || mb_strlen($content) > 4000 || $days < 1 || $days > 365) {
            $output->writeln('标题 1–100 字，正文 1–4000 字，有效期 1–365 天');

            return self::INVALID;
        }
        $output->writeln(InboxFacade::publish($title, $content, $days));

        return self::SUCCESS;
    }
}
