<?php

namespace ImapCleaner\Worker;

use ImapCleaner\Commands\ContinuousCleaner\Webserver;
use ImapCleaner\Storage\AccountRepository;
use ImapCleaner\Storage\ActivityLog;
use ImapCleaner\Storage\AccountVault;
use ImapCleaner\Storage\AccountSettings;
use ImapCleaner\Storage\SqliteStore;
use Symfony\Component\Console\Output\OutputInterface;

final readonly class WorkerManager
{
    public function __construct(
        private SqliteStore $db,
        private string $data,
        private bool $dry,
        private OutputInterface $output
    ) {
    }

    /** Validate all identities before any worker can change a mailbox. */
    private function workers(string $directory): array
    {
        $configs = [];
        foreach (new \DirectoryIterator($directory) as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'ini' || str_starts_with($file->getFilename(), '.')) {
                continue;
            }
            $path = $file->getPathname();
            $config = AccountConfiguration::createFromConfig(parse_ini_file($path, true, INI_SCANNER_TYPED) ?: []);
            $key = $config->identity();
            if (isset($configs[$key])) {
                throw new \InvalidArgumentException('Duplicate IMAP account in '.$file->getFilename());
            }
            $configs[$key] = [$path, $config];
        }
        if (!$configs) {
            throw new \InvalidArgumentException('No account INI files found');
        }
        uasort($configs, static fn ($a, $b) => strcmp($a[0], $b[0]));
        $accounts = new AccountRepository($this->db);
        $workers = [];
        foreach ($configs as $key => [$path, $config]) {
            $id = $this->dry ? $accounts->lookup($config) : $accounts->initialize($config);
            $account = ['id' => $id, 'email' => $config->emailAddress, 'accountName' => $config->accountName];
            $workers[] = new ManagedWorker($key, $path, $this->data, $account, $this->dry, $this->output);
        }
        return $workers;
    }

    private function synchronize(array &$workers, bool $locked): array
    {
        $rows = (new AccountSettings($this->db))->listing();
        $revisions = array_column($rows, 'revision', 'id');
        foreach ($workers as $id => $worker) {
            if (($revisions[$id] ?? null) !== $worker->revision) {
                $worker->requestStop();
                $worker->finish();
                unset($workers[$id]);
            }
        }
        $states = [];
        foreach ($rows as $row) {
            $id = $row['id'];
            $account = ['id' => $id, 'email' => $row['email'], 'accountName' => $row['name']];
            if ($locked || $row['mode'] === 'paused') {
                $states[] = [
                    'account' => $account, 'status' => $locked ? 'locked' : 'paused', 'timestamp' => time(),
                    'lastSuccessfulScan' => null, 'lastConnection' => null, 'nextScan' => null, 'error' => null,
                ];
                continue;
            }
            $key = AccountConfiguration::key($row['server'], $row['port'], $row['email']);
            $workers[$id] ??= new ManagedWorker(
                $key,
                '',
                $this->data,
                $account,
                $this->dry || $row['mode'] === 'dry',
                $this->output,
                $row['revision']
            );
            $states[] = $workers[$id]->poll();
        }
        return $states;
    }

    private function accountsLocked(): bool
    {
        try {
            AccountVault::unlock($this->db, !$this->dry);
            return false;
        } catch (\PDOException $error) {
            throw $error;
        } catch (\Throwable $error) {
            error_log(FailureLog::format('Account initialization failed', $error));
            $this->output->writeln('Accounts locked. Check IMAP_CLEANER_ENCRYPTION_PASSWORD and restart.');
            return true;
        }
    }

    public function run(string $directory, ?Webserver $web): void
    {
        $shutdown = new Shutdown();
        $managed = $directory === '';
        $locked = $managed ? null : false;
        $workers = $managed ? [] : $this->workers($directory);
        $tracker = new StatusTracker($this->data.'/status.json');
        $maintenance = $this->dry ? null : new ActivityLog($this->db, $workers[0]->account['id'] ?? 0);
        $nextCleanup = 0;
        $started = false;
        $states = [];
        $busy = false;
        try {
            while (!$shutdown->requested) {
                try {
                    $locked ??= $this->accountsLocked();
                    if (time() >= $nextCleanup) {
                        $maintenance?->prune();
                        $nextCleanup = time() + 3600;
                    }
                    $states = $managed ? $this->synchronize($workers, $locked)
                        : array_map(static fn ($worker) => $worker->poll(), $workers);
                    if ($busy) {
                        $this->output->writeln('Manager database access recovered.');
                        $busy = false;
                    }
                } catch (\PDOException $error) {
                    if (!SqliteStore::isBusy($error)) {
                        throw $error;
                    }
                    if (!$busy) {
                        $this->output->writeln(FailureLog::format('Manager database busy. Keeping workers running and retrying', $error), OutputInterface::OUTPUT_RAW);
                    }
                    $busy = true;
                    // Keep the last account snapshot. A failed read must never look like account removal.
                    $nextCleanup = max($nextCleanup, time() + 30);
                }
                $tracker->publishWorkers($states, $this->dry, false, $managed, $locked ?? false, $busy);
                if (!$started) {
                    $web?->start();
                    $started = true;
                }
                $web?->updateOutput();
                sleep(1);
            }
        } finally {
            $web?->stop();
            foreach ($workers as $worker) {
                $worker->requestStop();
            }
            foreach ($workers as $worker) {
                $worker->finish();
            }
            foreach ($states as &$state) {
                $state['status'] = 'stopped';
                $state['nextScan'] = null;
            }
            $tracker->publishWorkers($states, $this->dry, true, $managed, $locked ?? false);
        }
    }
}
