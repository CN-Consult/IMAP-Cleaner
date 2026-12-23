<?php

namespace ImapCleaner\Imap;

interface MailServer
{
    public function open(string $folder, bool $readOnly = false): ImapClient;

    /** @return iterable<string, int|false|null> Counts, false on count failure, null when omitted. */
    public function folders(bool $counts): iterable;
}
