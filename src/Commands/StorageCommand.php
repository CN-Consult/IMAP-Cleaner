<?php

namespace ImapCleaner\Commands;

use ImapCleaner\Storage\AccountRepository;
use ImapCleaner\Storage\SqliteRuleRepository;
use ImapCleaner\Storage\SqliteStore;
use ImapCleaner\Worker\AccountConfiguration;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class StorageCommand extends Command
{
    public function __construct(private string $operation)
    {
        parent::__construct('storage:'.$operation);
    }

    protected function configure(): void
    {
        $this->setDescription(match ($this->operation) {
            'import' => 'Merge legacy rules and statistics into SQLite',
            'export' => 'Export account rules to a new directory',
            'backup' => 'Save a snapshot of all accounts to a new file',
            'restore' => 'Restore a snapshot to a new database (IMAP_CLEANER_DB)',
        });
        if (in_array($this->operation, ['import', 'export'], true)) {
            $this->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Account INI file');
        }
        if ($this->operation !== 'import') {
            $this->addArgument('path', InputArgument::REQUIRED);
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->operation === 'backup') {
            SqliteStore::read(snapshot: true)->snapshot($input->getArgument('path'));
        } elseif ($this->operation === 'restore') {
            SqliteStore::read($input->getArgument('path'), snapshot: true)->snapshot(SqliteStore::path());
        } else {
            $path = $input->getOption('config');
            if (!$path || !is_readable($path)) {
                throw new \InvalidArgumentException('Specify a readable account file with --config');
            }
            $config = AccountConfiguration::createFromConfig(parse_ini_file($path, true, INI_SCANNER_TYPED) ?: []);
            $db = $this->operation === 'import' ? SqliteStore::open() : SqliteStore::read();
            $accounts = new AccountRepository($db);
            if ($this->operation === 'import') {
                $id = $accounts->initialize($config, true);
            } else {
                $id = $accounts->lookup($config) ?? throw new \RuntimeException('Account not imported');
                (new SqliteRuleRepository($db, $id))->export($input->getArgument('path'));
            }
            $output->writeln('Account rules: '.$db->query('SELECT COUNT(*) FROM rules WHERE account_id=?', [$id])->fetchColumn());
        }
        $output->writeln('Done');
        return self::SUCCESS;
    }
}
