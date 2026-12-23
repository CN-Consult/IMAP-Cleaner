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
        $lines = file($_filename);
        $validLines = array_filter($lines, function ($_line) {
            $trimmedLine = trim($_line);
            if (str_starts_with($trimmedLine, "#") || $trimmedLine == "") {
                return false;
            }
            return true;
        });
        //var_dump($validLines);
        //make sure that all lines are trimmed in case there are any whitespace characters at the beginning or end
        $trimedLines = array_map('trim', $validLines);

        $addresses = [];
        //now try to parse the mail-address
        foreach ($trimedLines as $trimmedLine) {
            if (str_contains($trimmedLine, "=")) { //we have a = in the line
                $exploded = explode("=", $trimmedLine);
                $addresses[$exploded[0]] = $exploded[1];
            } else {
                $addresses[$trimmedLine] = $trimmedLine;
            }
        }
        //var_dump($addresses);

        return $addresses;

    }

    /**
     * Adds an entry to the list as a new line to the end of the filename that the addresses where read from.
     *
     * @param string $_entry The list entry that should be added to the list.
     * @return bool true if the entry could be added successfully, false otherwise.
     */
    public function addMailAddress(string $_entry, string $_fullName = ""): bool
    {
        $listContents = file_get_contents($this->filename);
        $fullName = $_fullName;
        if ($fullName == "") {
            $fullName = $_entry;
        }
        $listContents .= "\n$_entry=$fullName";
        $listLength = strlen($listContents);
        if (file_put_contents($this->filename, $listContents) == $listLength) {
            return true;
        } else {
            return false;
        }
    }
}
