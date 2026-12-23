<?php

namespace ImapCleaner\Commands\ContinuousCleaner;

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
        $this->updateStatus();
    }

    /**
     * Sets the accounts that the process handles.
     * This is used to update the account information in the status.
     * @param Account[] $_accounts
     * @return void
     */
    public function setAccounts(array $_accounts)
    {
        $this->status->numAccounts = count($_accounts);
        foreach ($_accounts as $account) {
            $this->status->accounts[] = $account->getInfoForStatus();
        }
        $this->saveStatus();
    }

    /**
     * Updates the status.
     * \b Note: The status is only really updated once a second, so you are free to call this method as oftehn as you like.
     * @param string $_status A status-string what the process is currently doing.
     * @return void
     */
    public function updateStatus($_status = "idle")
    {
        $currentTime = microtime(true);
        $timeSinceLastUpdate = $currentTime - $this->lastUpdateTime;
        if ($timeSinceLastUpdate > 1) {
            $this->status->timestamp = time();
            $this->status->memUsage = memory_get_usage(true);
            $this->status->memUsageHuman = $this->bytes2HumanString($this->status->memUsage);
            $this->status->memUsageHistory[] = $this->status->memUsage;
            if (count($this->status->memUsageHistory) > 100) {
                array_shift($this->status->memUsageHistory);
            }
            $this->status->status = $_status;
            $this->status->runtimeSecs = time() - $this->startTime;
            $this->status->runtimeHuman = $this->secs2HumanString($this->status->runtimeSecs);

            $this->saveStatus();
            $this->lastUpdateTime = $currentTime;
        }

    }

    /**
     * Saves the status to the statusfile-
     * @return void
     */
    private function saveStatus()
    {
        file_put_contents($this->savePath, json_encode($this->status));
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
