<?php

namespace ImapCleaner\Storage;

use ImapCleaner\Classification\Classifier;
use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\RuleMatcher;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Decision\Decision;
use ImapCleaner\Mail\MailAddress;
use ImapCleaner\Mail\MailParseException;
use LogicException;

final readonly class ReviewRepository
{
    private SqliteRuleRepository $rules;
    private ActivityLog $log;

    public function __construct(private SqliteStore $db, private int $account)
    {
        $this->log = new ActivityLog($db, $account);
        $this->rules = new SqliteRuleRepository($db, $account);
    }

    public function open(int $messageId, string $preview = '', ?string $receivedAt = null, ?MailParseException $issue = null): void
    {
        $this->db->query(
            'INSERT INTO reviews(message_id,preview,received_at,sender_issue) SELECT id,?,?,? FROM messages WHERE id=? AND account_id=?
             ON CONFLICT(message_id) DO UPDATE SET preview=excluded.preview,received_at=excluded.received_at,sender_issue=excluded.sender_issue
             WHERE reviews.decision IS NULL AND (reviews.preview IS NULL OR reviews.sender_issue IS NULL AND excluded.sender_issue IS NOT NULL)',
            [$preview, $receivedAt, $issue?->issue, $messageId, $this->account]
        );
        if ($issue) {
            $this->db->query(
                'UPDATE messages SET subject=? WHERE id=? AND account_id=? AND sender IS NULL
                 AND EXISTS (SELECT 1 FROM reviews WHERE message_id=messages.id AND decision IS NULL)',
                [$issue->subject, $messageId, $this->account]
            );
        }
    }

    public function countOpen(): int
    {
        return (int) $this->db->query(
            'SELECT COUNT(*) FROM reviews r JOIN messages m ON m.id=r.message_id WHERE m.account_id=? AND r.decision IS NULL',
            [$this->account]
        )->fetchColumn();
    }

    public function pending(): array
    {
        return $this->db->query(
            'SELECT r.id,r.deferred_at,m.folder,m.uid_validity,m.uid,m.sender,m.display_name,m.subject,COALESCE(r.received_at,m.received_at) AS received_at
             FROM reviews r JOIN messages m ON m.id=r.message_id
             WHERE m.account_id=? AND r.decision IS NULL ORDER BY r.deferred_at,r.id',
            [$this->account]
        )->fetchAll();
    }

    public function detail(int $id): ?array
    {
        $row = $this->db->query(
            'SELECT r.preview,r.sender_issue,m.sender FROM reviews r JOIN messages m ON m.id=r.message_id
             WHERE r.id=? AND r.decision IS NULL AND m.account_id=?',
            [$id, $this->account]
        )->fetch();
        if (!$row) {
            return null;
        }
        return ['preview' => $row['preview'], 'sender_issue' => $row['sender_issue']] + self::patterns($row['sender']);
    }

    public static function patterns(?string $sender): array
    {
        $wildcards = $broad = [];
        if ($sender) {
            foreach (Decision::options(new MailAddress($sender)) as $key => $decision) {
                if (str_starts_with($key, 'black:*.')) {
                    $wildcards[] = substr($key, 6);
                    if ($decision->newRule?->isBroad()) {
                        $broad[] = substr($key, 6);
                    }
                }
            }
        }
        return compact('wildcards', 'broad');
    }

    public function revision(array $rows): string
    {
        return hash('sha256', serialize([$this->account, array_column($rows, 'deferred_at', 'id')]));
    }

    public function context(): string
    {
        $settings = $this->db->query('SELECT revision FROM account_settings WHERE account_id=?', [$this->account])->fetchColumn();
        return 'review-'.hash('sha256', serialize([$this->account, $settings]));
    }

    public function decide(int $reviewId, string $choice, ?string $revision = null, ?ReviewImpact $impact = null): void
    {
        $this->db->transaction(function () use ($reviewId, $choice, $revision, $impact) {
            if ($impact && $impact->context !== $this->context()) {
                throw new LogicException('Account settings changed. Refresh the queue.');
            }
            if (!$impact && $revision !== null && $this->revision($this->pending()) !== $revision) {
                throw new LogicException('Review queue changed');
            }
            $row = $this->db->query(
                'SELECT m.id,m.sender,m.display_name FROM reviews r JOIN messages m ON m.id=r.message_id
                 WHERE r.id=? AND r.decision IS NULL AND m.account_id=?',
                [$reviewId, $this->account]
            )->fetch();
            if (!$row) {
                throw new LogicException('Review not open for this account');
            }
            $source = $revision === null ? 'CLI' : 'Web';
            if ($choice === 'later') {
                $impact?->check([$reviewId]);
                $this->log->write('review', $source.' · Deferred', $row['id']);
                $this->db->query('UPDATE reviews SET deferred_at=? WHERE id=?', [(new \DateTimeImmutable())->format('Y-m-d H:i:s.u'), $reviewId]);
                return;
            }
            $single = Decision::single($choice);
            $decision = $single ? Decision::once($single)
                : ($row['sender'] ? Decision::options(new MailAddress($row['sender']))[$choice] ?? null : null);
            if (!$decision) {
                throw new LogicException('Invalid review choice');
            }
            $affected = [$reviewId];
            if ($impact && $decision->newRule) {
                $matcher = new RuleMatcher();
                $matcher->add($decision->newRule);
                $affected = [];
                foreach ($this->pending() as $candidate) {
                    if ($candidate['sender'] && $matcher->match(new MailAddress($candidate['sender']))) {
                        $affected[] = $candidate['id'];
                    }
                }
            }
            $impact?->check($affected);
            $this->close($reviewId, $choice, $source.' decision · '.$choice, $decision->verdict, $decision->newRule);
            if ($decision->newRule) {
                $this->rules->learn($decision->newRule, $row['display_name'], $revision === null ? 'cli' : 'web');
                $this->rules->hit($decision->newRule);
                $this->applyRules($impact ? array_fill_keys($affected, true) : null);
            }
        });
    }

    /** Already validated and reserved in the MCP submission transaction. */
    public function spamOnce(int $id, int $run): void
    {
        if (!$this->detail($id)) {
            throw new LogicException('Review no longer available.');
        }
        $this->close($id, 'spam:once', "MCP #$run · Spam once", Verdict::Spam);
    }

    private function close(int $id, string $choice, string $reason, ?Verdict $verdict = null, ?Rule $rule = null): void
    {
        $message = $this->db->query('SELECT message_id FROM reviews WHERE id=?', [$id])->fetchColumn();
        $this->log->write('review', $reason, $message, $verdict, $rule);
        $this->db->query("UPDATE messages SET subject='', display_name='' WHERE id=?", [$message]);
        $this->db->query('UPDATE reviews SET preview=NULL,decision=?,decided_at=CURRENT_TIMESTAMP WHERE id=?', [$choice, $id]);
        if ($choice !== 'missing') {
            $this->db->query('INSERT INTO actions(review_id) VALUES(?)', [$id]);
        }
    }

    public function applyRules(?array $affected = null): void
    {
        $classifier = new Classifier($this->rules->all());
        foreach ($this->pending() as $row) {
            if ($affected === null || isset($affected[$row['id']])) {
                $this->applyRule($classifier, $row);
            }
        }
    }

    private function applyRule(Classifier $classifier, array $row): void
    {
        if ($row['sender'] && ($rule = $classifier->match(new MailAddress($row['sender'])))) {
            $this->rules->hit($rule);
            $this->close($row['id'], $rule->verdict->value.':rule', 'Matched rule in quarantine', $rule->verdict, $rule);
        }
    }

    /** Only the background sweep can commit in chunks. Web and MCP decisions stay atomic. */
    public function reconcile(string $folder, int $validity, array $active, ?\Closure $progress = null): void
    {
        $ids = $this->db->query(
            'SELECT r.id FROM reviews r JOIN messages m ON m.id=r.message_id
             WHERE m.account_id=? AND r.decision IS NULL ORDER BY r.id',
            [$this->account]
        )->fetchAll(\PDO::FETCH_COLUMN);
        $total = count($ids);
        $done = 0;
        $version = null;
        $classifier = null;
        if ($progress) {
            $progress(0, $total);
        }
        foreach (array_chunk($ids, 100) as $batch) {
            $this->db->transaction(function () use ($batch, $folder, $validity, $active, &$version, &$classifier) {
                // Other connections can change rules or resolve reviews between commits.
                $current = $this->db->query('PRAGMA data_version')->fetchColumn();
                if ($current !== $version || !$classifier) {
                    $classifier = new Classifier($this->rules->all());
                    $version = $current;
                }
                $rows = $this->db->query(
                    'SELECT r.id,m.folder,m.uid_validity,m.uid,m.sender FROM reviews r JOIN messages m ON m.id=r.message_id
                     WHERE r.id IN (SELECT value FROM json_each(?)) AND m.account_id=? AND r.decision IS NULL ORDER BY r.id',
                    [json_encode($batch, JSON_THROW_ON_ERROR), $this->account]
                )->fetchAll();
                foreach ($rows as $row) {
                    if ($row['folder'] !== $folder || $row['uid_validity'] !== $validity || !isset($active[$row['uid']])) {
                        $this->close($row['id'], 'missing', 'Message gone or mailbox identity changed');
                    } else {
                        $this->applyRule($classifier, $row);
                    }
                }
            });
            $done += count($batch);
            if ($progress) {
                $progress($done, $total);
            }
        }
    }

    public function pendingActions(int $limit = PHP_INT_MAX): array
    {
        return $this->db->query(
            "SELECT a.id,r.decision,m.folder,m.uid_validity,m.uid FROM actions a
             JOIN reviews r ON r.id=a.review_id JOIN messages m ON m.id=r.message_id
             WHERE m.account_id=? AND a.state!='done' ORDER BY a.state='failed',a.id LIMIT ?",
            [$this->account, $limit]
        )->fetchAll();
    }

    public function actionState(int $id, string $state, ?string $outcome = null, ?string $target = null): void
    {
        $this->db->transaction(function () use ($id, $state, $outcome, $target) {
            $message = $this->db->query(
                'SELECT m.id FROM actions a JOIN reviews r ON r.id=a.review_id JOIN messages m ON m.id=r.message_id
                 WHERE a.id=? AND m.account_id=?',
                [$id, $this->account]
            )->fetchColumn();
            if (!$message) {
                throw new LogicException('Unknown action');
            }
            $this->db->query('UPDATE actions SET state=?,outcome=? WHERE id=?', [$state, $outcome, $id]);
            if ($state === 'failed') {
                $this->log->write('error', 'Review move failed · retry pending', $message, target: $target);
            } elseif ($state === 'done') {
                $reason = $outcome === 'moved' ? 'Review move completed' : 'Move skipped · message gone or mailbox identity changed';
                $this->log->write('action', $reason, $message, target: $target);
            }
        });
    }
}
