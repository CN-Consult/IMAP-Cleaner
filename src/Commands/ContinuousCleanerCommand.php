<?php

namespace ImapCleaner\Commands;

use ImapCleaner\Worker\AccountConfiguration;
use ImapCleaner\Commands\ContinuousCleaner\ConsoleDecisionPrompt;
use ImapCleaner\Imap\ImapServer;
use ImapCleaner\Storage\FileRuleRepository;
use ImapCleaner\Worker\MailboxScanner;
use ImapCleaner\Commands\ContinuousCleaner\WorkerQuestionHelper;
use ImapCleaner\Statistics\Factory;
use ImapCleaner\Worker\StatusTracker;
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
        $config = AccountConfiguration::createFromConfig($this->loadConfig($_input));
        $prompt = $_input->getOption('interactive')
            ? new ConsoleDecisionPrompt(new WorkerQuestionHelper($statusTracker), $_input, $_output)
            : null;
        $scanner = new MailboxScanner(
            $config,
            new ImapServer($config->server, $config->imapPort, $config->emailAddress, $config->password),
            new FileRuleRepository($config->whitelistDirectory, $config->graylistDirectory, $config->blacklistDirectory),
            Factory::create($config->emailAddress),
            $statusTracker,
            static fn (string $line) => $_output->writeln($line, OutputInterface::OUTPUT_RAW),
            $prompt ? $prompt(...) : null,
            $_input->getOption('dryMode')
        );

        $statusTracker->setAccounts([$config]);
        $webServer = new Webserver($_input->getOption("webServerPort"), $_output);
        $webServer->start();
        $retry = 2;
        for (;;) {
            try {
                $scanner->scan();
                $retry = 2;
                $wait = 20;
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
