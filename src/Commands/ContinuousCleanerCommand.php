<?php

namespace ImapCleaner\Commands;

use ImapCleaner\Commands\ContinuousCleaner\AccountConfiguration;
use ImapCleaner\Commands\ContinuousCleaner\Account;
use ImapCleaner\Commands\ContinuousCleaner\WorkerQuestionHelper;
use ImapCleaner\Commands\ContinuousCleaner\StatsDB\Factory;
use ImapCleaner\Commands\ContinuousCleaner\StatusTracker;
use ImapCleaner\Commands\ContinuousCleaner\Webserver;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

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
        $this->addOption("dryMode", null, InputOption::VALUE_NONE, "Read only. Do not change messages, rules or counters");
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

        $statusTracker->setAccounts([$mainAccount]);
        $webServer = new Webserver($_input->getOption("webServerPort"), $_output);
        $webServer->start();
        $helper = new WorkerQuestionHelper($statusTracker);
        $retry = 2;
        for (;;) {
            try {
                $mainAccount->doCleanup($statusTracker, $helper, $interactive, $dryMode);
                $retry = 2;
                $wait = $sleepTime;
                $statusTracker->schedule($wait, 'idle');
            } catch (\Symfony\Component\Console\Exception\MissingInputException $e) {
                throw $e;
            } catch (\Exception $e) {
                $wait = $retry;
                $retry = min(60, $retry * 2);
                $statusTracker->schedule($wait, $e instanceof ImapConnectionException ? 'reconnecting' : 'retrying');
                $_output->writeln("Scan failed: ".$e->getMessage().". Retrying in $wait seconds.", OutputInterface::OUTPUT_RAW);
            }
            $_output->writeln("Sleeping $wait seconds before continuing.");
            for ($second = 0; $second < $wait; $second++) {
                $webServer->updateOutput();
                sleep(1);
                $statusTracker->heartbeat();
            }
        }
    }
}
