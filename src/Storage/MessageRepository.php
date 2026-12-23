<?php

namespace ImapCleaner\Storage;

use ImapCleaner\Classification\Verdict;
use ImapCleaner\Mail\Message;

final readonly class MessageRepository
{
    public function __construct(private SqliteStore $db, private int $account)
    {
    }

    /** The key refers to the source mailbox, never to the post-MOVE destination. */
    public function remember(string $folder, int $validity, int $uid, ?Message $mail, bool $review = true): int
    {
        $key = [$this->account, $folder, $validity, $uid];
        $this->db->query(
            'INSERT INTO messages(account_id,folder,uid_validity,uid,sender,received_at,subject,display_name)
             VALUES(?,?,?,?,?,?,?,?) ON CONFLICT DO NOTHING',
            [...$key, $mail?->sender->value, ($mail?->date ?? new \DateTimeImmutable())->format(DATE_ATOM), $review ? $mail?->subject ?? '' : '', $review ? $mail?->displayName ?? '' : '']
        );
        return (int) $this->db->query(
            'SELECT id FROM messages WHERE account_id=? AND folder=? AND uid_validity=? AND uid=?',
            $key
        )->fetchColumn();
    }

    public function markProcessed(int $id, Verdict $verdict): bool
    {
        return $this->db->query(
            'INSERT INTO processed(message_id,verdict)
             SELECT id,? FROM messages WHERE id=? AND account_id=? ON CONFLICT DO NOTHING',
            [$verdict->value, $id, $this->account]
        )->rowCount() === 1;
    }
}
