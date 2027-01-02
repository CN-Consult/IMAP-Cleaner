<?php

namespace ImapCleaner\Imap;

final readonly class ImapServer implements MailServer
{
    public function __construct(
        private string $host,
        private int $port,
        private string $user,
        #[\SensitiveParameter] private string $password,
        private ?\ImapCleaner\Storage\MoveJournal $journal = null
    ) {
    }

    public function open(string $folder, bool $readOnly = false): MailboxSession
    {
        return MailboxSession::open($this->host, $this->port, $this->user, $this->password, $folder, $readOnly, $this->journal);
    }

    public function folders(bool $counts): iterable
    {
        $prefix = '{'.$this->host.':'.$this->port.'/imap/ssl}';
        imap_errors();
        $imap = @imap_open($prefix, $this->user, $this->password, OP_HALFOPEN | OP_READONLY, 1);
        if (!$imap) {
            throw ImapFailure::diagnose(implode(' ', imap_errors() ?: []), 'connect');
        }
        try {
            $mailboxes = @imap_getmailboxes($imap, $prefix, '*');
            if ($mailboxes === false) {
                throw ImapFailure::diagnose(implode(' ', imap_errors() ?: []), 'folders');
            }
            foreach ($mailboxes as $mailbox) {
                $count = null;
                if ($counts && !($mailbox->attributes & LATT_NOSELECT)) {
                    $status = imap_status($imap, $mailbox->name, SA_MESSAGES);
                    $count = $status === false ? false : $status->messages;
                }
                yield str_replace($prefix, '', $mailbox->name) => $count;
            }
        } finally {
            imap_close($imap);
        }
    }
}
