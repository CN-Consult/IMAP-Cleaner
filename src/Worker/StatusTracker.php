<?php

namespace ImapCleaner\Worker;

/**
 * Tracks the status of the process for the webinterface.
 * updateStatus() must be called regularly.
 */
class StatusTracker
{
    private $status;
    private $startTime;
    private $savePath;
    private $lastUpdateTime;

    public function __construct($_savePath)
    {
        $this->savePath = $_savePath;
        $this->status = new \stdClass();
        $this->status->numAccounts = 0;
        $this->status->accounts = [];
        $this->startTime = time();
        $this->lastUpdateTime = 0;
        //update the status directly at the beginning so that we have the correct data
        $this->status->lastSuccessfulScan = null;
        $this->status->lastConnection = null;
        $this->status->error = null;
        $this->status->nextScan = null;
        $this->updateStatus('starting');
    }

    /**
     * Sets the accounts that the process handles.
     * This is used to update the account information in the status.
     * @param AccountConfiguration[] $_accounts
     * @return void
     */
    public function setAccounts(array $_accounts, ?int $accountId = null, bool $dryRun = false)
    {
        $this->status->dryRun = $dryRun;
        $this->status->retentionDays = \ImapCleaner\Storage\ActivityLog::retention();
        $this->status->numAccounts = count($_accounts);
        foreach ($_accounts as $account) {
            $this->status->accounts[] = ['id' => $accountId, 'email' => $account->emailAddress, 'accountName' => $account->accountName];
        }
        $this->saveStatus();
    }

    public function publishWorkers(array $workers, bool $dry, bool $stopped = false, bool $managed = false, bool $locked = false, bool $busy = false): void
    {
        $this->status->databaseBusy = $busy;
        $this->status->managed = $managed;
        $this->status->locked = $locked;
        $this->status->accounts = array_column($workers, 'account');
        $this->status->workers = $workers;
        $this->status->numAccounts = count($workers);
        $this->status->dryRun = $dry;
        $this->status->retentionDays = \ImapCleaner\Storage\ActivityLog::retention();
        $this->status->status = $stopped ? 'stopped' : 'running';
        $this->heartbeat(true);
    }

    public function progress(int $done, int $total): void
    {
        $this->status->progress = compact('done', 'total');
        $this->heartbeat($done === $total);
    }

    public function reviewStage(string $stage, int $done = 0, int $total = 0): void
    {
        $changed = ($this->status->reviewProgress['stage'] ?? null) !== $stage;
        $this->status->reviewProgress = compact('stage', 'done', 'total');
        if ($stage === 'sync') {
            $this->status->quarantineRemaining = $total - $done;
        }
        $this->heartbeat($changed || $done === $total);
    }

    public function simulation(array $counts): void
    {
        $this->status->simulation = $counts;
    }

    public function connected(): void
    {
        $this->status->lastConnection = time();
        $this->heartbeat(true);
    }

    public function scanContext(): string
    {
        $reviews = $this->status->status === 'processing reviews';
        $progress = $reviews ? ($this->status->reviewProgress ?? null) : ($this->status->progress ?? null);
        $phase = $this->status->status.($reviews && $progress ? ' '.$progress['stage'] : '');
        return 'Scan exception during '.$phase.($progress ? " ({$progress['done']}/{$progress['total']})" : '');
    }

    public function failure(bool $connection, \Exception $error): string
    {
        $reason = $connection ? 'IMAP connection failed' : match ($this->status->status) {
            'connecting' => 'IMAP login or mailbox selection failed',
            'loading rules' => 'Could not load rules',
            'processing reviews' => 'Quarantine synchronization failed',
            default => 'Inbox processing failed',
        };
        if ($error instanceof \ImapCleaner\Imap\ImapFailure) {
            $reason = $error->getMessage();
        }
        if ($error instanceof \PDOException) {
            $reason = match ((int) ($error->errorInfo[1] ?? 0)) {
                5, 6 => 'SQLite database is busy or locked',
                13 => 'SQLite storage is full',
                default => 'Database operation failed. Check the container logs',
            };
        }
        if ($error instanceof ScanBoundaryChanged) {
            $reason = 'Mailbox identity changed. Pause and reset the new arrivals starting point in Accounts.';
        }
        $this->status->error = ['reason' => $reason, 'time' => time()];
        return $reason;
    }

    public function schedule(int $seconds, string $state): void
    {
        $now = time();
        if ($state === 'idle') {
            $this->status->error = null;
            $this->status->lastSuccessfulScan = $now;
        }
        $this->status->nextScan = $now + $seconds;
        $this->updateStatus($state);
    }

    public function updateStatus(string $state): void
    {
        if (($this->status->status ?? null) === $state) {
            $this->heartbeat();
            return;
        }
        if (!in_array($state, ['idle', 'reconnecting', 'retrying'], true)) {
            $this->status->nextScan = null;
        }
        if ($state === 'processing reviews') {
            $this->status->reviewProgress = null;
        }
        $this->status->status = $state;
        $this->heartbeat(true);
    }

    public function heartbeat(bool $force = false): void
    {
        $now = time();
        if (!$force && $this->lastUpdateTime === $now) {
            return;
        }
        $this->status->timestamp = $now;
        $this->status->memUsage = memory_get_usage(true);
        $this->status->memUsageHuman = $this->bytes2HumanString($this->status->memUsage);
        $this->status->runtimeSecs = $now - $this->startTime;
        $this->status->runtimeHuman = $this->secs2HumanString($this->status->runtimeSecs);
        $this->saveStatus();
        $this->lastUpdateTime = $now;
    }

    private function saveStatus(): void
    {
        $temp = $this->savePath.'.tmp';
        $json = json_encode($this->status, JSON_THROW_ON_ERROR);
        if (file_put_contents($temp, $json) !== strlen($json) || !rename($temp, $this->savePath)) {
            throw new \RuntimeException('Cannot write worker status');
        }
    }

    /**
     * Converts an amount of seconds to a human-readable string.
     *
     * @param int $secs The number of seconds to convert
     * @param bool $_short Short output
     * @return string A human-readable string
     */
    private function secs2HumanString(int $secs, bool $_short = false): string
    {
        if ($_short) {
            $units = array(
                "w" => 7 * 24 * 3600,
                "d" => 24 * 3600,
                "h" => 3600,
                "m" => 60,
                "s" => 1,
            );
        } else {
            $units = array(
                "week" => 7 * 24 * 3600,
                "day" => 24 * 3600,
                "hour" => 3600,
                "minute" => 60,
                "second" => 1,
            );
        }

        // specifically handle zero
        if ($secs == 0) {
            return "0 seconds";
        }

        $s = "";

        foreach ($units as $name => $divisor) {
            $quot = intval($secs / $divisor);
            if ($quot) {
                if ($_short) {
                    $s .= $quot . $name;
                } else {
                    $s .= "$quot $name";
                    $s .= (abs($quot) > 1 ? "s" : "");
                }
                $s .= ", ";
                $secs -= $quot * $divisor;
            }
        }

        return substr($s, 0, -2);
    }

    /**
     * Converts bytes to a more human reaadable strgin
     * @param int $bytes The number of bytes to convert
     * @param $dec
     * @return string
     */
    private function bytes2HumanString(int $bytes, $dec = 2): string
    {

        $size   = array('B', 'kB', 'MB', 'GB', 'TB', 'PB', 'EB', 'ZB', 'YB');
        $factor = intdiv(strlen((string) $bytes) - 1, 3);
        if ($factor == 0) {
            $dec = 0;
        }

        return sprintf("%.{$dec}f %s", $bytes / (1024 ** $factor), $size[$factor]);

    }

}
