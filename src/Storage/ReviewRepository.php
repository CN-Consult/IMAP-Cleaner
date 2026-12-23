<?php

namespace ImapCleaner\Storage;

/** Storage primitives for step 5. Only enqueue after the destination UID is known. */
final readonly class ReviewRepository
{
    public function __construct(private SqliteStore $db, private int $account)
    {
    }

    public function open(int $messageId): void
    {
        $this->db->query(
            'INSERT INTO reviews(message_id) SELECT id FROM messages WHERE id=? AND account_id=? ON CONFLICT DO NOTHING',
            [$messageId, $this->account]
        );
    }

    public function pending(): array
    {
        return $this->db->query(
            'SELECT r.id,m.folder,m.uid_validity,m.uid,m.sender FROM reviews r JOIN messages m ON m.id=r.message_id
             WHERE m.account_id=? AND r.decision IS NULL ORDER BY r.id',
            [$this->account]
        )->fetchAll();
    }

    public function decide(int $reviewId, string $choice): void
    {
        $this->db->transaction(function () use ($reviewId, $choice) {
            $result = $this->db->query(
                'UPDATE reviews SET decision=?,decided_at=CURRENT_TIMESTAMP WHERE id=? AND decision IS NULL
                 AND message_id IN (SELECT id FROM messages WHERE account_id=?)',
                [$choice, $reviewId, $this->account]
            );
            if ($result->rowCount() !== 1) {
                throw new \LogicException('Review not open for this account');
            }
            $this->db->query('INSERT INTO actions(review_id) VALUES(?)', [$reviewId]);
        });
    }

    public function pendingActions(): array
    {
        return $this->db->query(
            "SELECT a.id,r.decision,m.folder,m.uid_validity,m.uid FROM actions a
             JOIN reviews r ON r.id=a.review_id JOIN messages m ON m.id=r.message_id
             WHERE m.account_id=? AND a.state='pending' ORDER BY a.id",
            [$this->account]
        )->fetchAll();
    }
}
