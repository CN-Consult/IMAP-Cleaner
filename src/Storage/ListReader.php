<?php

namespace ImapCleaner\Storage;

/**
 * The list-reader reads mail-addresses from .list files.
 * Every line is considered to be one address.
 * Lines starting with # and empty lines are ignored.
 * If the line contains a = then value before the = is considered the mail-address and everything after it is considered the full name of the address.
 * Example-file:
 * john.doe@example.com=John Doe
 * newsletter@example.com
 */
class ListReader
{
    public function readAddressesFrom(string $_filename): array
    {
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
}
