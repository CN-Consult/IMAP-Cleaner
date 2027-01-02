<?php

namespace ImapCleaner\Commands;

use ImapCleaner\Worker\AccountConfiguration;
use ImapCleaner\Commands\ContinuousCleaner\ConsoleDecisionPrompt;
use ImapCleaner\Imap\ImapServer;
use ImapCleaner\Storage\FileRuleRepository;
use ImapCleaner\Worker\MailboxScanner;
use ImapCleaner\Worker\ReviewProcessor;
use ImapCleaner\Worker\Shutdown;
use ImapCleaner\Worker\WorkerManager;
use Symfony\Component\Console\Input\InputArgument;
use ImapCleaner\Commands\ContinuousCleaner\WorkerQuestionHelper;
use ImapCleaner\Statistics\Database;
use ImapCleaner\Storage\AccountRepository;
use ImapCleaner\Storage\SqliteRuleRepository;
use ImapCleaner\Storage\SqliteStore;
use ImapCleaner\Storage\ActivityLog;
use ImapCleaner\Worker\StatusTracker;
use ImapCleaner\Worker\FailureLog;
use ImapCleaner\Commands\ContinuousCleaner\Webserver;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[\Symfony\Component\Console\Attribute\AsCommand('mailbox:continuousCleaner')]
class ContinuousCleanerCommand extends BaseImapCommand
{
    protected const EMAIL_MODE = InputArgument::OPTIONAL;

    public function interact(InputInterface $_input, OutputInterface $_output): void
    {
        if ($_input->getOption('config') && !is_dir((string) $_input->getOption('config'))) {
            parent::interact($_input, $_output);
        }
    }

    public function configure(): void
    {
        $this->setDescription('Manage accounts in the dashboard or supply an INI file or directory (-c)');
        parent::configure();
        $this->addOption("no-web", null, InputOption::VALUE_NONE, "Run the worker without the dashboard");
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
        $source = (string) $_input->getOption('config');
        $child = getenv('IMAP_CLEANER_CHILD');
        $data = dirname(__DIR__, 2).'/data';
        if (!is_dir($data) && !mkdir($data, 0700, true) && !is_dir($data)) {
            throw new \RuntimeException('Cannot create status directory');
        }
        $webServer = $_input->getOption('no-web') ? null : new Webserver($_input->getOption("webServerPort"), $_output);
        $managed = $source === '';
        $directory = !$managed && is_dir($source);
        $manager = $directory || ($managed && $child === false);
        if (($directory && $child !== false) || (($manager || $managed) && $_input->getOption('interactive'))) {
            throw new \InvalidArgumentException('Use a single INI file for interactive decisions.');
        }
        $interval = 20;
        $config = null;
        if (!$manager) {
            if ($managed) {
                [$config, $interval, $readOnly] = (new \ImapCleaner\Storage\AccountSettings(SqliteStore::read()))
                    ->configuration((int) getenv('IMAP_CLEANER_ACCOUNT'), (string) getenv('IMAP_CLEANER_REVISION'));
            } else {
                $config = AccountConfiguration::createFromConfig($this->loadConfig($_input));
            }
        }
        $statusPath = $data.'/status.json';
        if ($child !== false) {
            if ($child !== $config->identity() || $webServer) {
                throw new \RuntimeException('Worker configuration changed. Restart the manager.');
            }
            $statusPath = $data.'/status-'.$child.'.json';
        }
        // One coordinator owns the shared status file. Child processes own separate files.
        $lock = fopen($statusPath.'.lock', 'ce');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new \RuntimeException('A continuous cleaner is already running for this installation.');
        }
        $dry = $_input->getOption('dryMode') || ($readOnly ?? false);
        $db = $dry
            ? (is_file(SqliteStore::path()) ? SqliteStore::read() : SqliteStore::open(':memory:'))
            : SqliteStore::open();
        if ($manager) {
            (new WorkerManager($db, $data, $dry, $_output))->run($source, $webServer);
            return self::SUCCESS;
        }
        $accounts = new AccountRepository($db);
        $id = $dry || $child !== false ? $accounts->lookup($config) : $accounts->initialize($config);
        if (!$dry && $id === null) {
            throw new \RuntimeException('Worker account is not initialized. Restart the manager.');
        }
        $rules = $id === null
            ? new FileRuleRepository($config->whitelistDirectory, $config->graylistDirectory, $config->blacklistDirectory)
            : new SqliteRuleRepository($db, $id);
        $statusTracker = new StatusTracker($statusPath);
        $shutdown = new Shutdown();
        $prompt = $_input->getOption('interactive')
            ? new ConsoleDecisionPrompt(new WorkerQuestionHelper($statusTracker, $shutdown), $_input, $_output)
            : null;
        $server = new ImapServer($config->server, $config->imapPort, $config->emailAddress, $config->password, $dry ? null : new \ImapCleaner\Storage\MoveJournal($db, $id));
        $processor = $dry ? null : new ReviewProcessor($db, $id, $config, $server, $statusTracker, $shutdown);
        $scanner = new MailboxScanner(
            $config,
            $server,
            $rules,
            new Database($db, $id ?? 0),
            $statusTracker,
            static fn (string $line) => $_output->writeln($line, OutputInterface::OUTPUT_RAW),
            $prompt ? $prompt(...) : null,
            $dry,
            $shutdown,
            $managed ? new \ImapCleaner\Storage\ScanCache($dry ? SqliteStore::open() : $db, $id, $config->mailbox, ($readOnly ?? false) ? (string) getenv('IMAP_CLEANER_REVISION') : null) : null
        );

        $statusTracker->setAccounts([$config], $id, $dry);
        $webServer?->start();
        $log = $dry ? null : new ActivityLog($db, $id);
        if ($child === false) {
            $log?->prune();
        }
        $log?->write('worker', 'Worker started');
        $nextCleanup = time() + 3600;
        $retry = 2;
        $failed = false;
        while (!$shutdown->requested) {
            try {
                if ($child === false && time() >= $nextCleanup) {
                    $log?->prune();
                    $nextCleanup = time() + 3600;
                }
                $scanner->scan();
                if ($processor && !$shutdown->requested) {
                    $statusTracker->updateStatus('processing reviews');
                    $processor->process();
                }
                if ($failed) {
                    $log?->write('worker', 'Scan recovered');
                    $failed = false;
                }
                $retry = 2;
                $wait = $interval;
                $statusTracker->schedule($wait, 'idle');
            } catch (\Symfony\Component\Console\Exception\MissingInputException $e) {
                throw $e;
            } catch (\Exception $e) {
                $_output->writeln(FailureLog::format($statusTracker->scanContext(), $e), OutputInterface::OUTPUT_RAW);
                $wait = $retry;
                $retry = min(60, $retry * 2);
                $connection = $e instanceof ImapConnectionException || ($e instanceof \ImapCleaner\Imap\ImapFailure && $e->connection);
                $reason = $statusTracker->failure($connection, $e);
                $failed = true;
                $statusTracker->schedule($wait, $connection ? 'reconnecting' : 'retrying');
                try {
                    $log?->write('error', $reason." · retry in $wait seconds");
                } catch (\PDOException $logError) {
                    $_output->writeln(FailureLog::format('Could not write activity log', $logError), OutputInterface::OUTPUT_RAW);
                }
                $_output->writeln("Scan failed: $reason. Retrying in $wait seconds.", OutputInterface::OUTPUT_RAW);
            }
            if ($shutdown->requested) {
                break;
            }
            $_output->writeln("Sleeping $wait seconds before continuing.");
            for ($second = 0; $second < $wait && !$shutdown->requested; $second++) {
                $webServer?->updateOutput();
                sleep(1);
                $statusTracker->heartbeat();
            }
        }
        $webServer?->stop();
        $statusTracker->updateStatus('stopped');
        $log?->write('worker', 'Worker stopped');
        return self::SUCCESS;
    }
}
