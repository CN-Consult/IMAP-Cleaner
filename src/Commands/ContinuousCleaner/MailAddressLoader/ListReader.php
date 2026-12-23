<?php

namespace ImapCleaner\Commands\ContinuousCleaner\MailAddressLoader;

/**
 * The list-reader reads mail-addresses from .list files.
 * Every line is considered to be one address.
 * Lines starting with # and empty lines are ignored.
 * If the line contains a = then value before the = is considered the mail-address and everything after it is considered the full name of the address.
 * Example-file:
 * john.doe@example.com=John Doe
 * newsletter@example.com
 */
class ListReader extends BaseReader
{
    protected $filename;

    /**
     * @inheritDoc
     */
    public function canRead(string $_filename): bool
    {
        if (str_ends_with($_filename, ".list")) {
            return true;
        } else {
            return false;
        }
    }

    /**
     * @inheritDoc
     */
    public function readAddressesFrom(string $_filename): array
    {
        $this->filename = $_filename;
        $lines = file($_filename, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            throw new \RuntimeException("Cannot read rule file $_filename");
        }
        $addresses = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $at = strpos($line, '@');
            $separator = strpos($line, '=', $at === false ? 0 : $at);
            if ($separator === false) {
                $addresses[$line] = $line;
            } else {
                $addresses[substr($line, 0, $separator)] = substr($line, $separator + 1);
            }
        }
        return $addresses;
    }

    protected function append(string $rule): void
    {
        $line = "\n".$rule;
        if (file_put_contents($this->filename, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
            throw new \RuntimeException('Failed to persist rule');
        }
    }

    public function addMailAddress(string $_entry, string $_fullName = ""): bool
    {
        $this->append($_entry.'='.str_replace(["\r", "\n"], ' ', $_fullName ?: $_entry));
        return true;
    }
}
