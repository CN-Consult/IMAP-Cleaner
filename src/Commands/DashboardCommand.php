<?php

namespace ImapCleaner\Commands;

use ImapCleaner\Commands\ContinuousCleaner\Webserver;
use ImapCleaner\Worker\Shutdown;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('dashboard:serve', 'Serve the dashboard independently of the cleaner')]
final class DashboardCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('port', null, InputOption::VALUE_REQUIRED, 'HTTP port', 8080);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $shutdown = new Shutdown();
        $server = new Webserver($input->getOption('port'), $output);
        $server->start();
        try {
            while (!$shutdown->requested) {
                sleep(1);
                $server->updateOutput();
            }
        } finally {
            $server->stop();
        }
        return self::SUCCESS;
    }
}
