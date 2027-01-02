<?php

namespace ImapCleaner\Commands;

use ImapCleaner\Commands\ContinuousCleaner\ConsoleDecisionPrompt;
use ImapCleaner\Imap\ImapServer;
use ImapCleaner\Mail\MailAddress;
use ImapCleaner\Mail\Message;
use ImapCleaner\Storage\AccountRepository;
use ImapCleaner\Storage\SqliteStore;
use ImapCleaner\Worker\AccountConfiguration;
use ImapCleaner\Worker\ReviewProcessor;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class ReviewCommand extends Command
{
    public function __construct(private string $operation)
    {
        parent::__construct('review:'.$operation);
    }

    protected function configure(): void
    {
        $this->setDescription(match ($this->operation) {
            'list' => 'List stored open reviews and pending moves without contacting IMAP',
            'interactive' => 'Decide open reviews and queue matching moves',
            'process' => 'Synchronize quarantine and execute queued moves',
        });
        $this->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Account INI file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $path = $input->getOption('config');
        if (!$path || !is_readable($path)) {
            throw new \InvalidArgumentException('Specify a readable account file with --config');
        }
        $config = AccountConfiguration::createFromConfig(parse_ini_file($path, true, INI_SCANNER_TYPED) ?: []);
        $db = $this->operation === 'list' ? SqliteStore::read() : SqliteStore::open();
        $accounts = new AccountRepository($db);
        $account = $this->operation === 'process'
            ? $accounts->initialize($config)
            : $accounts->lookup($config) ?? throw new \RuntimeException('Run review:process to initialize this account');
        $server = new ImapServer($config->server, $config->imapPort, $config->emailAddress, $config->password, new \ImapCleaner\Storage\MoveJournal($db, $account));
        $processor = new ReviewProcessor($db, $account, $config, $server);
        $reviews = $processor->reviews;
        if ($this->operation === 'process') {
            $output->writeln('Moved: '.$processor->process());
        } elseif ($this->operation === 'interactive') {
            if (!$input->isInteractive()) {
                throw new \InvalidArgumentException('Interactive input required');
            }
            $prompt = new ConsoleDecisionPrompt(new QuestionHelper(), $input, $output);
            $skipped = [];
            while ($pending = $reviews->pending()) {
                $row = null;
                foreach ($pending as $candidate) {
                    if (!isset($skipped[$candidate['id']])) {
                        $row = $candidate;
                        break;
                    }
                }
                if (!$row) {
                    break;
                }
                $message = $row['sender'] ? new Message(
                    new MailAddress($row['sender']),
                    $row['display_name'],
                    $row['subject'],
                    new \DateTimeImmutable($row['received_at'])
                ) : null;
                $choice = $prompt->review($message, $row['id']);
                if ($choice === 'later') {
                    $skipped[$row['id']] = true;
                    continue;
                }
                $reviews->decide($row['id'], $choice);
            }
        }
        $pending = $reviews->pending();
        if ($this->operation === 'list') {
            foreach ($pending as $row) {
                $sender = $row['sender'] ?? '[unknown sender]';
                $output->writeln("#$row[id] $row[received_at] $sender $row[subject]", OutputInterface::OUTPUT_RAW);
            }
        }
        $output->writeln('Open: '.count($pending).' / Queued: '.count($reviews->pendingActions()));
        return self::SUCCESS;
    }
}
