<?php

namespace ImapCleaner\Storage;

use DateTimeImmutable;
use ImapCleaner\Imap\ImapClient;
use ImapCleaner\Mail\MailAddress;
use ImapCleaner\Mail\Message;
use RuntimeException;

final readonly class ScanCache
{
    public function __construct(private SqliteStore $db, private int $account, private string $folder, public ?string $revision = null)
    {
    }

    public function simulation(): ?DryReviews
    {
        return $this->revision === null ? null : new DryReviews($this->db, $this->account);
    }

    /** @return array<int,string> Explicit decisions apply only to this folder generation. */
    public function singleDecisions(int $validity): array
    {
        return $this->db->query(
            'SELECT uid,once_verdict FROM scan_cache WHERE account_id=? AND folder=? AND validity=? AND once_verdict IS NOT NULL',
            [$this->account, $this->folder, $validity]
        )->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    public function decisionRun(int $validity, int $uid): ?int
    {
        return $this->db->query(
            'SELECT once_run FROM scan_cache WHERE account_id=? AND folder=? AND validity=? AND uid=?',
            [$this->account, $this->folder, $validity, $uid]
        )->fetchColumn() ?: null;
    }

    /** Skip redundant activity transactions after a worker restart. */
    public function recordedAllows(int $validity, array $uids): array
    {
        return array_fill_keys($this->db->query(
            "SELECT uid FROM messages m JOIN processed p ON p.message_id=m.id
             WHERE m.account_id=? AND m.folder=? AND m.uid_validity=? AND p.verdict='white'
             AND m.uid IN (SELECT value FROM json_each(?))",
            [$this->account, $this->folder, $validity, json_encode($uids, JSON_THROW_ON_ERROR)]
        )->fetchAll(\PDO::FETCH_COLUMN), true);
    }

    public function candidates(ImapClient $client): array
    {
        $validity = $client->uidValidity ?: throw new RuntimeException('Missing UIDVALIDITY');
        $settings = $this->db->query(
            'SELECT scope,scan_days,scan_date,start_validity,start_uid FROM account_settings WHERE account_id=? AND mailbox=?',
            [$this->account, $this->folder]
        )->fetch();
        if (!$settings) {
            throw new RuntimeException('Missing scan settings');
        }
        $since = match ($settings['scope']) {
            'days' => new DateTimeImmutable('today -'.($settings['scan_days'] - 1).' days'),
            'since' => new DateTimeImmutable($settings['scan_date']),
            'all', 'new' => null,
        };
        $minimum = null;
        if ($settings['scope'] === 'new') {
            $minimum = $settings['start_uid'];
            if ($minimum === null) {
                $minimum = $client->nextUid();
                $this->db->query(
                    "UPDATE account_settings SET start_validity=?,start_uid=? WHERE account_id=? AND mailbox=? AND scope='new' AND start_uid IS NULL",
                    [$validity, $minimum, $this->account, $this->folder]
                );
            } elseif ($validity !== $settings['start_validity']) {
                // A replacement folder cannot safely inherit the old UID boundary.
                throw new \ImapCleaner\Worker\ScanBoundaryChanged();
            }
        }
        $uids = $client->unreadUids($since?->format('d-M-Y'), $minimum);
        $this->db->query(
            'DELETE FROM scan_cache WHERE account_id=? AND (folder!=? OR validity!=? OR uid NOT IN (SELECT value FROM json_each(?)))',
            [$this->account, $this->folder, $validity, json_encode($uids, JSON_THROW_ON_ERROR)]
        );
        return $uids;
    }

    /** @return array<int,Message|null> A null sender needs manual review. */
    public function load(int $validity, array $uids): array
    {
        $rows = $this->db->query(
            'SELECT uid,sender,mail_date,legacy_id FROM scan_cache WHERE account_id=? AND folder=? AND validity=?
             AND uid IN (SELECT value FROM json_each(?))',
            [$this->account, $this->folder, $validity, json_encode($uids, JSON_THROW_ON_ERROR)]
        );
        $messages = [];
        foreach ($rows as $row) {
            $messages[$row['uid']] = $row['sender'] === null ? null : new Message(
                new MailAddress($row['sender']),
                '',
                '',
                new DateTimeImmutable($row['mail_date']),
                $row['legacy_id']
            );
        }
        return $messages;
    }

    /** @param array<int,Message|null> $messages */
    public function save(int $validity, array $messages): void
    {
        if (!$messages) {
            return;
        }
        $values = [];
        $params = [];
        foreach ($messages as $uid => $message) {
            $values[] = '(?,?,?,?,?,?,?)';
            array_push(
                $params,
                $this->account,
                $this->folder,
                $validity,
                $uid,
                $message?->sender->value,
                $message?->date->format(DATE_ATOM),
                $message?->uniqueIdentifier()
            );
        }
        $this->db->query(
            'INSERT INTO scan_cache(account_id,folder,validity,uid,sender,mail_date,legacy_id) VALUES '.implode(',', $values).' ON CONFLICT DO NOTHING',
            $params
        );
    }
}
