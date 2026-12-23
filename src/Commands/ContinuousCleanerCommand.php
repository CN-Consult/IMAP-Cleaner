<?php

namespace ImapCleaner\Commands;

use ImapCleaner\Commands\ContinuousCleaner\AccountConfiguration;
use ImapCleaner\Commands\ContinuousCleaner\Account;
use ImapCleaner\Commands\ContinuousCleaner\StatsDB\Database;
use ImapCleaner\Commands\ContinuousCleaner\StatsDB\Factory;
use ImapCleaner\Commands\ContinuousCleaner\StatusTracker;
use ImapCleaner\Commands\ContinuousCleaner\Webserver;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

#[\Symfony\Component\Console\Attribute\AsCommand('mailbox:continuousCleaner')]
class ContinuousCleanerCommand extends BaseImapCommand
{
    public function configure(): void
    {
        $this->setDescription("Continuously keeps the inbox clean of unwanted mails by moving mails fom unknown senders to a specified mailbox.\nNote: This uses the config file and also supports all options for multiple accounts configured through separate ini-sections.");
        parent::configure();
        $this->addOption("webServerPort", null, InputOption::VALUE_REQUIRED, "The port of the webserver", 8080);
        $this->addOption("accountName", null, InputOption::VALUE_REQUIRED, "The name of the account for the webinterface.");
        $this->addOption("whitelistDirectory", "w", InputOption::VALUE_REQUIRED, "The directory where to load whitelist email addresses from. Supported formats are .vcf-files and simple line-delimited files with a .list ending.");
        $this->addOption("graylistDirectory", "g", InputOption::VALUE_REQUIRED, "The directory where to load graylist email addresses from. Supported formats are .vcf-files and simple line-delimited files with a .list ending.");
        $this->addOption("blacklistDirectory", "b", InputOption::VALUE_REQUIRED, "The directory where to load blacklist email addresses from. Supported formats are .vcf-files and simple line-delimited files with a .list ending.");
        $this->addOption("spamTargetFolder", null, InputOption::VALUE_REQUIRED, "The IMAP target folder where unknown and blacklisted mails should be moved to.");
        $this->addOption("graylistTargetFolder", null, InputOption::VALUE_REQUIRED, "The IMAP target folder where graylisted mails should be moved to.");
        $this->addOption("interactive", "i", InputOption::VALUE_NONE, "If the continous cleaner should run in interactive mode and ask what it should do with unknown mails");
        $this->addOption("dryMode", null, InputOption::VALUE_NONE, "If dry-mode is activated, no mails are moved");
    }

    public function execute(InputInterface $_input, OutputInterface $_output): int
    {
        $statusTracker = new StatusTracker("data/status.json");
        $config = $this->loadConfig($_input);
        $dryMode = $_input->getOption("dryMode");
        $interactive = $_input->getOption("interactive");
        $sleepTime = 20;

        $accountConfiguration = AccountConfiguration::createFromConfig($config);
        $statsDB = Factory::create($accountConfiguration->emailAddress);
        $mainAccount = new Account($accountConfiguration, $statsDB, $_input, $_output);

        $accounts = [$mainAccount];
        //TODO: Load other accounts from the config

        $statusTracker->setAccounts($accounts);


        $webServer = new Webserver($_input->getOption("webServerPort"), $_output);
        $webServer->start();
        for (;;) {
            $statusTracker->updateStatus();
            $webServer->updateOutput();
            foreach ($accounts as $account) {
                if ($account->isCleanupNeeded()) {
                    $account->doCleanup($statusTracker, $this->getHelper('question'), $interactive, $dryMode);
                }
                $statusTracker->updateStatus();
            }
            $_output->writeln("Sleeping $sleepTime seconds before continuing.");
            sleep($sleepTime);
        }

    }

}
