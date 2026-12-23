<?php

namespace ImapCleaner\Commands\ContinuousCleaner\MailAddressLoader;

/**
 * Interface used by all Mail-Address Loaders.
 * Inherit from this class and implement the abstract methods.
 */
abstract class BaseReader
{
    /**
     * Checks if this reader is able to read mail-addresses from the given filename
     * @param string $_filename The filename that should be checked.
     * @return bool true if reading this file is possible
     */
    abstract public function canRead(string $_filename): bool;

    /**
     * Read all addresses contained in \d $_filename and returns an array of all found addresses
     * @param string $_filename The filename to load addresses from
     * @return array An array that contains the read addresses as keys! The values can be the Full names of the people if supported by the fileformat
     */
    abstract public function readAddressesFrom(string $_filename): array;
}
