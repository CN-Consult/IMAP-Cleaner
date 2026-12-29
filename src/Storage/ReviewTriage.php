<?php

namespace ImapCleaner\Storage;

use InvalidArgumentException;
use LogicException;

final readonly class ReviewTriage
{
    private const STATES = ['needs-triage', 'in-triage', 'needs-manual-triage'];

    public function __construct(private SqliteStore $db, private int $account, private bool $dry)
    {
    }

    public function version(): string
    {
        // A lease can expire while a newer manual entry still holds the maximum version.
        return $this->db->query("SELECT COALESCE(MAX(version),0)||'-'||COUNT(*) FROM current_triage WHERE account_id=?", [$this->account])->fetchColumn();
    }

    private function source(): string
    {
        return $this->dry
            ? " FROM current_triage t JOIN dry_reviews d ON d.account_id=t.account_id AND d.validity=t.validity
                JOIN account_settings a ON a.account_id=t.account_id AND a.mailbox=t.folder AND a.mode='dry'
                WHERE t.account_id=? AND t.uid IN (SELECT value FROM dry_reviews s, json_each(s.uids) WHERE s.account_id=?1)"
            : ' FROM current_triage t JOIN reviews r ON r.id=t.review_id WHERE t.account_id=? AND r.decision IS NULL';
    }

    public function entries(): array
    {
        return $this->db->query(
            'SELECT COALESCE(t.uid,t.review_id),t.state,t.reason,t.actor,t.updated_at,t.version'.$this->source(),
            [$this->account]
        )->fetchAll(\PDO::FETCH_UNIQUE | \PDO::FETCH_ASSOC);
    }

    public function counts(int $open): array
    {
        $counts = array_fill_keys(self::STATES, 0);
        foreach ($this->db->query('SELECT t.state,COUNT(*) AS n'.$this->source().' GROUP BY t.state', [$this->account]) as $row) {
            $counts[$row['state']] = $row['n'];
        }
        $counts['needs-triage'] = max(0, $open - $counts['in-triage'] - $counts['needs-manual-triage']);
        return $counts;
    }

    public function change(int $id, string $context, int $version, string $state, string $reason): void
    {
        $reason = trim($reason);
        if (!in_array($state, self::STATES, true) || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Choose a triage status and use at most 500 characters for the reason.');
        }
        $this->db->transaction(function () use ($id, $context, $version, $state, $reason) {
            if ($this->dry) {
                $simulation = new DryReviews($this->db, $this->account);
                $row = $simulation->currentMessage($id, $context);
                $key = [null, $row['mailbox'], $row['validity'], $id];
            } else {
                $reviews = new ReviewRepository($this->db, $this->account);
                if ($reviews->context() !== $context || !$reviews->detail($id)) {
                    throw new LogicException('Review no longer available for this account.');
                }
                $key = [$id, null, null, null];
            }
            $current = $this->db->query(
                'SELECT version FROM current_triage WHERE account_id=? AND review_id IS ? AND folder IS ? AND validity IS ? AND uid IS ?',
                [$this->account, ...$key]
            )->fetchColumn();
            if ((int) $current !== $version) {
                throw new LogicException('Triage changed elsewhere. Refresh before editing this message.');
            }
            $this->db->query(
                'INSERT OR REPLACE INTO review_triage(account_id,review_id,folder,validity,uid,state,reason,actor) VALUES(?,?,?,?,?,?,?,?)',
                [$this->account, ...$key, $state, $reason, 'Web']
            );
        });
    }
}
