<?php

namespace ImapCleaner\Storage;

use DirectoryTree\ImapEngine\Exceptions\ImapCommandException;
use ImapCleaner\Imap\ImapFailure;

/** Persist the gap between IMAP COPY and deletion. Never retry an ambiguous COPY. */
final readonly class MoveJournal
{
    public function __construct(private SqliteStore $db, private int $account)
    {
    }

    public function pending(string $folder, int $validity): array
    {
        return $this->db->query(
            'SELECT uid,target,phase FROM move_journal WHERE account_id=? AND folder=? AND validity=?',
            [$this->account, $folder, $validity]
        )->fetchAll();
    }

    public function forget(string $folder, int $validity, int $uid): void
    {
        $this->db->query(
            'DELETE FROM move_journal WHERE account_id=? AND folder=? AND validity=? AND uid=?',
            [$this->account, $folder, $validity, $uid]
        );
    }

    public function prepare(string $folder, int $validity, int $uid, string $target, callable $copy): void
    {
        $key = [$this->account, $folder, $validity, $uid];
        $row = $this->db->query('SELECT phase,target FROM move_journal WHERE account_id=? AND folder=? AND validity=? AND uid=?', $key)->fetch();
        if ($row) {
            if ($row['phase'] === 'copying' || $row['target'] !== $target) {
                throw ImapFailure::operation('Previous IMAP copy needs verification. Check source and destination before retrying');
            }
        } else {
            $this->db->query("INSERT INTO move_journal(account_id,folder,validity,uid,target,phase) VALUES(?,?,?,?,?,'copying')", [...$key, $target]);
            try {
                $copy();
            } catch (ImapCommandException $e) {
                // Tagged NO/BAD is a definite rejection. A lost connection is ambiguous.
                $this->forget($folder, $validity, $uid);
                throw $e;
            }
            $this->db->query("UPDATE move_journal SET phase='copied' WHERE account_id=? AND folder=? AND validity=? AND uid=?", $key);
        }
    }

    public function deleting(string $folder, int $validity, int $uid): void
    {
        if (!$this->db->query(
            "UPDATE move_journal SET phase='deleting' WHERE account_id=? AND folder=? AND validity=? AND uid=? AND phase IN ('copied','deleting')",
            [$this->account, $folder, $validity, $uid]
        )->rowCount()) {
            throw ImapFailure::operation('Missing IMAP copy confirmation');
        }
    }
}
