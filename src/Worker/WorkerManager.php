<?php

namespace ImapCleaner\Worker;

use ImapCleaner\Commands\ContinuousCleaner\Webserver;
use ImapCleaner\Storage\AccountRepository;
use ImapCleaner\Storage\ActivityLog;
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

    public function run(string $directory, ?Webserver $web): void
    {
        $shutdown = new Shutdown();
        $workers = $this->workers($directory);
        $tracker = new StatusTracker($this->data.'/status.json');
        $maintenance = $this->dry ? null : new ActivityLog($this->db, $workers[0]->account['id']);
        $nextCleanup = 0;
        $started = false;
        try {
            while (!$shutdown->requested) {
                if (time() >= $nextCleanup) {
                    $maintenance?->prune();
                    $nextCleanup = time() + 3600;
                }
                $states = [];
                foreach ($workers as $worker) {
                    $states[] = $worker->poll();
                }
                $tracker->publishWorkers($states, $this->dry);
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
            $states = [];
            foreach ($workers as $worker) {
                $states[] = $worker->finish();
            }
            $tracker->publishWorkers($states, $this->dry, true);
        }
    }
}
