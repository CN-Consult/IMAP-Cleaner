<?php

namespace ImapCleaner\Storage;

use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\RuleScope;
use ImapCleaner\Classification\Verdict;
use InvalidArgumentException;

final readonly class ActivityLog
{
    private const KINDS = ['classification', 'review', 'action', 'worker', 'error'];

    public function __construct(private SqliteStore $db, private int $account)
    {
    }

    public static function retention(): int
    {
        $raw = getenv('IMAP_CLEANER_LOG_DAYS');
        if ($raw === false || $raw === '') {
            return 30;
        }
        $days = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);
        if (!$days) {
            throw new InvalidArgumentException('IMAP_CLEANER_LOG_DAYS must be between 1 and 3650');
        }
        return $days;
    }

    public function write(
        string $kind,
        string $reason,
        ?int $message = null,
        ?Verdict $verdict = null,
        ?Rule $rule = null,
        ?string $target = null
    ): void {
        $pattern = $rule?->scope === RuleScope::Wildcard ? '*.'.$rule->value : $rule?->value;
        $this->db->query(
            'INSERT INTO events(account_id,message_id,kind,reason,verdict,rule_scope,pattern,target)
             SELECT ?,?,?,?,?,?,?,? WHERE ? IS NULL OR EXISTS (SELECT 1 FROM messages WHERE id=? AND account_id=?)',
            [$this->account, $message, $kind, $reason, $verdict?->value, $rule?->scope->value, $pattern, $target,
                $message, $message, $this->account]
        );
    }

    /** Installation-wide maintenance. Unfinished actions, open reviews and UID markers survive. */
    public function prune(): void
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::retention() * 86400);
        $this->db->transaction(function () use ($cutoff) {
            $this->db->query('DELETE FROM events WHERE created_at < ?', [$cutoff]);
            $this->db->query(
                "DELETE FROM actions WHERE state='done' AND review_id IN
                 (SELECT id FROM reviews WHERE decided_at < ? AND NOT EXISTS
                  (SELECT 1 FROM events WHERE events.message_id=reviews.message_id))",
                [$cutoff]
            );
            $this->db->query(
                'DELETE FROM reviews WHERE decided_at < ? AND NOT EXISTS (SELECT 1 FROM actions WHERE review_id=reviews.id)
                 AND NOT EXISTS (SELECT 1 FROM events WHERE events.message_id=reviews.message_id)',
                [$cutoff]
            );
            $unused = 'NOT EXISTS (SELECT 1 FROM events WHERE events.message_id=messages.id)
                       AND NOT EXISTS (SELECT 1 FROM reviews WHERE reviews.message_id=messages.id)';
            $this->db->query("DELETE FROM messages WHERE $unused AND NOT EXISTS (SELECT 1 FROM processed WHERE message_id=messages.id)");
            $this->db->query("UPDATE messages SET sender=NULL,display_name='',subject='',received_at='' WHERE received_at!='' AND $unused");
        });
    }

    public function search(array $filter): array
    {
        $where = ['e.account_id=?'];
        $params = [$this->account];
        $kind = $filter['kind'] ?? '';
        if ($kind !== '') {
            if (!in_array($kind, self::KINDS, true)) {
                throw new InvalidArgumentException('Unknown event type');
            }
            $where[] = 'e.kind=?';
            $params[] = $kind;
        }
        if (!empty($filter['verdict'])) {
            $where[] = 'e.verdict=?';
            $params[] = Verdict::from($filter['verdict'])->value;
        }
        foreach (['from', 'to'] as $key) {
            $date = $filter[$key] ?? '';
            if ($date === '') {
                continue;
            }
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));
            if (!$day || $day->format('Y-m-d') !== $date) {
                throw new InvalidArgumentException('Invalid date');
            }
            $where[] = $key === 'from' ? 'e.created_at>=?' : 'e.created_at<?';
            $params[] = ($key === 'from' ? $day : $day->modify('+1 day'))->format('Y-m-d');
        }
        if (!empty($filter['to']) && ($filter['from'] ?? '') > $filter['to']) {
            throw new InvalidArgumentException('Start must precede end');
        }
        $q = trim($filter['q'] ?? '');
        if ($q !== '') {
            $where[] = "instr(lower(coalesce(m.sender,'') || ' ' || coalesce(e.pattern,'') || ' ' || e.reason || ' ' ||
                        coalesce(m.folder,'') || ' ' || coalesce(m.uid,'') || ' ' || coalesce(e.target,'')),lower(?))>0";
            $params[] = $q;
        }
        $page = max(0, min((int) ($filter['page'] ?? 0), 1000000));
        $from = ' FROM events e LEFT JOIN messages m ON m.id=e.message_id AND m.account_id=e.account_id WHERE '.implode(' AND ', $where);
        $total = (int) $this->db->query('SELECT COUNT(*)'.$from, $params)->fetchColumn();
        $page = min($page, intdiv(max(0, $total - 1), 25));
        $items = $this->db->query(
            'SELECT e.id,e.kind,e.reason,e.verdict,e.rule_scope,e.pattern,e.target,e.created_at,
                    m.sender,m.folder,m.uid,m.uid_validity'.$from.' ORDER BY e.created_at DESC,e.id DESC LIMIT 25 OFFSET ?',
            [...$params, $page * 25]
        )->fetchAll();
        return compact('items', 'total', 'page');
    }

    public function counts(string $since): array
    {
        return $this->db->query(
            "SELECT count(*) AS scanned,count(CASE WHEN verdict='black' THEN 1 END) AS spam
             FROM events WHERE account_id=? AND created_at>=? AND kind='classification'",
            [$this->account, $since]
        )->fetch();
    }

    public function overview(int $days, ?int $retention = null): array
    {
        if (!in_array($days, [1, 7, 30], true)) {
            throw new InvalidArgumentException('Unknown period');
        }
        $days = min($days, $retention ?? self::retention());
        $params = [$this->account, gmdate('Y-m-d H:i:s', time() - $days * 86400)];
        $summary = $this->counts($params[1]);
        $domains = $this->db->query(
            "SELECT substr(m.sender,instr(m.sender,'@')+1) AS label,count(*) AS hits
             FROM events e JOIN messages m ON e.message_id=m.id
             WHERE e.account_id=? AND e.created_at>=? AND e.kind='classification' AND m.sender IS NOT NULL
             GROUP BY label ORDER BY hits DESC,label LIMIT 5",
            $params
        )->fetchAll();
        $wildcards = $this->db->query(
            "SELECT pattern AS label,verdict,count(*) AS hits FROM events
             WHERE account_id=? AND created_at>=? AND rule_scope='wildcard'
             GROUP BY pattern,verdict ORDER BY hits DESC,pattern,verdict LIMIT 5",
            $params
        )->fetchAll();
        $pending = (new ReviewRepository($this->db, $this->account))->countOpen();
        $queued = $this->db->query(
            "SELECT count(*) FROM actions a JOIN reviews r ON r.id=a.review_id JOIN messages m ON m.id=r.message_id
             WHERE m.account_id=? AND a.state!='done'",
            [$this->account]
        )->fetchColumn();
        return $summary + compact('days', 'domains', 'wildcards', 'pending', 'queued');
    }
}
