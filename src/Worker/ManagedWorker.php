<?php

namespace ImapCleaner\Worker;

use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

final class ManagedWorker
{
    private Process $process;
    private string $statusPath;
    private int $restartAt = 0;
    private int $delay = 2;
    private array $state;

    public function __construct(
        string $key,
        string $config,
        string $data,
        public readonly array $account,
        bool $dry,
        private readonly OutputInterface $output,
        public readonly ?string $revision = null
    ) {
        $this->statusPath = $data.'/status-'.$key.'.json';
        $this->state = [
            'account' => $account, 'status' => 'starting', 'timestamp' => time(),
            'lastSuccessfulScan' => null, 'lastConnection' => null, 'nextScan' => null, 'error' => null,
            'runtimeHuman' => '—', 'memUsageHuman' => '—', 'simulation' => null, 'progress' => null,
            'reviewProgress' => null, 'quarantineRemaining' => null,
        ];
        $cmd = [PHP_BINARY, dirname(__DIR__, 2).'/imap-cleaner.php', 'mailbox:continuousCleaner', '-n', '--no-web'];
        $env = ['IMAP_CLEANER_CHILD' => $key, 'IMAP_CLEANER_WEB_PASSWORD' => false];
        if ($revision !== null) {
            $env['IMAP_CLEANER_ACCOUNT'] = (string) $account['id'];
            $env['IMAP_CLEANER_REVISION'] = $revision;
        } else {
            array_push($cmd, '-c', $config);
        }
        $this->state['dryRun'] = $dry;
        if ($dry) {
            $cmd[] = '--dryMode';
        }
        $this->process = new Process($cmd, env: $env, timeout: null);
    }

    public function poll(): array
    {
        $now = time();
        if ($this->process->isStarted() && !$this->process->isRunning() && !$this->restartAt) {
            $this->restartAt = $now + $this->delay;
            $this->delay = min(60, 2 * $this->delay);
            $this->state['status'] = 'retrying';
            $this->state['nextScan'] = $this->restartAt;
            $this->state['error'] = ['reason' => 'Worker exited unexpectedly', 'time' => $now];
            $this->output->writeln('['.$this->account['accountName'].'] Worker stopped. Restart scheduled.', OutputInterface::OUTPUT_RAW);
        }
        if ($now < $this->restartAt) {
            $this->state['timestamp'] = $now;
            return $this->state;
        }
        if (!$this->process->isRunning()) {
            if (is_file($this->statusPath)) {
                unlink($this->statusPath);
            }
            $this->restartAt = 0;
            $this->state['status'] = 'starting';
            $this->state['timestamp'] = $now;
            $this->state['nextScan'] = null;
            $this->process->start(function ($type, $line) {
                $this->output->write('['.$this->account['accountName'].'] '.$line, false, OutputInterface::OUTPUT_RAW);
            });
        }
        $this->process->clearOutput()->clearErrorOutput();
        if (is_file($this->statusPath)) {
            $child = json_decode(file_get_contents($this->statusPath), true, flags: JSON_THROW_ON_ERROR);
            if (isset($child['accounts'][0]) && $child['accounts'][0]['id'] === $this->account['id']) {
                $this->state = array_replace($this->state, array_intersect_key($child, $this->state));
                if ($child['status'] === 'idle') {
                    $this->delay = 2;
                }
            }
        }
        return $this->state;
    }

    public function requestStop(): void
    {
        if ($this->process->isRunning()) {
            try {
                $this->process->signal(15);
            } catch (\Symfony\Component\Process\Exception\RuntimeException) {
                // A worker can exit between the status check and the signal.
            }
        }
    }

    public function finish(): array
    {
        $this->process->stop(3);
        $this->state['status'] = 'stopped';
        $this->state['nextScan'] = null;
        return $this->state;
    }
}
