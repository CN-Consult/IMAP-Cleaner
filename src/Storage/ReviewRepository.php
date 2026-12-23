<?php

namespace ImapCleaner\Storage;

use ImapCleaner\Classification\Classifier;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Decision\Decision;
use ImapCleaner\Mail\MailAddress;
use LogicException;

final readonly class ReviewRepository
{
    private SqliteRuleRepository $rules;

    public function __construct(private SqliteStore $db, private int $account)
    {
        $this->rules = new SqliteRuleRepository($db, $account);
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
            'SELECT r.id,m.folder,m.uid_validity,m.uid,m.sender,m.display_name,m.subject,m.received_at
             FROM reviews r JOIN messages m ON m.id=r.message_id
             WHERE m.account_id=? AND r.decision IS NULL ORDER BY r.id',
            [$this->account]
        )->fetchAll();
    }

    public function decide(int $reviewId, string $choice): void
    {
        $this->db->transaction(function () use ($reviewId, $choice) {
            $row = $this->db->query(
                'SELECT m.sender,m.display_name FROM reviews r JOIN messages m ON m.id=r.message_id
                 WHERE r.id=? AND r.decision IS NULL AND m.account_id=?',
                [$reviewId, $this->account]
            )->fetch();
            if (!$row) {
                throw new LogicException('Review not open for this account');
            }
            $decision = match ($choice) {
                'allow:once' => Decision::once(Verdict::Allow),
                'spam:once' => Decision::once(Verdict::Spam),
                default => $row['sender'] ? Decision::options(new MailAddress($row['sender']))[$choice] ?? null : null,
            };
            if (!$decision) {
                throw new LogicException('Invalid review choice');
            }
            $this->close($reviewId, $choice);
            if ($decision->newRule) {
                $this->rules->import($decision->newRule, $row['display_name'], 'cli');
                $this->applyRules();
            }
        });
    }

    private function close(int $id, string $choice): void
    {
        $this->db->query('UPDATE reviews SET decision=?,decided_at=CURRENT_TIMESTAMP WHERE id=?', [$choice, $id]);
        if ($choice !== 'missing') {
            $this->db->query('INSERT INTO actions(review_id) VALUES(?)', [$id]);
        }
    }

    private function applyRules(): void
    {
        $classifier = new Classifier($this->rules->all());
        foreach ($this->pending() as $row) {
            if ($row['sender'] && ($rule = $classifier->match(new MailAddress($row['sender'])))) {
                $this->close($row['id'], $rule->verdict->value.':rule');
            }
        }
    }

    public function reconcile(string $folder, int $validity, array $active): void
    {
        $this->db->transaction(function () use ($folder, $validity, $active) {
            foreach ($this->pending() as $row) {
                if ($row['folder'] !== $folder || $row['uid_validity'] !== $validity || !isset($active[$row['uid']])) {
                    $this->close($row['id'], 'missing');
                }
            }
            $this->applyRules();
        });
    }

    public function pendingActions(): array
    {
        return $this->db->query(
            "SELECT a.id,r.decision,m.folder,m.uid_validity,m.uid FROM actions a
             JOIN reviews r ON r.id=a.review_id JOIN messages m ON m.id=r.message_id
             WHERE m.account_id=? AND a.state!='done' ORDER BY a.id",
            [$this->account]
        )->fetchAll();
    }

    public function actionState(int $id, string $state, ?string $outcome = null): void
    {
        $this->db->query(
            'UPDATE actions SET state=?,outcome=? WHERE id=? AND review_id IN
             (SELECT r.id FROM reviews r JOIN messages m ON r.message_id=m.id WHERE m.account_id=?)',
            [$state, $outcome, $id, $this->account]
        );
    }
}
