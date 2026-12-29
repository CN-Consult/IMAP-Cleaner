<?php

namespace ImapCleaner\Mcp;

use ImapCleaner\Classification\Classifier;
use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\RuleMatcher;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Imap\ImapServer;
use ImapCleaner\Mail\DomainRules;
use ImapCleaner\Mail\MailAddress;
use ImapCleaner\Storage\AccountSettings;
use ImapCleaner\Storage\DryReviews;
use ImapCleaner\Storage\ReviewRepository;
use ImapCleaner\Storage\SqliteRuleRepository;
use ImapCleaner\Storage\SqliteStore;
use LogicException;

/** All queries start with a single granted account. Only open reviews can be previewed. */
final readonly class Queue
{
    public string $context;
    public ?array $scan;
    private string $source;

    public function __construct(private SqliteStore $db, private int $account, bool $dry)
    {
        if ($dry) {
            $reviews = new DryReviews($db, $account);
            $this->scan = $reviews->snapshot();
            if (!$this->scan || $this->scan['rules_hash'] !== $reviews->rulesHash()) {
                throw new LogicException('Wait for a completed scan.');
            }
            $this->context = $reviews->context($this->scan);
            $this->source = "SELECT c.uid AS id,c.sender,NULL AS subject,NULL AS preview,NULL AS received_at,t.state,t.run_id
                FROM dry_reviews d JOIN account_settings a ON a.account_id=d.account_id AND a.mode='dry'
                JOIN json_each(d.uids) u CROSS JOIN scan_cache c ON c.account_id=d.account_id
                AND c.folder=a.mailbox AND c.validity=d.validity AND c.uid=u.value
                LEFT JOIN current_triage t ON t.account_id=c.account_id AND t.folder=c.folder AND t.validity=c.validity AND t.uid=c.uid
                WHERE d.account_id=? AND d.revision=?";
        } else {
            $this->scan = null;
            $this->context = (new ReviewRepository($db, $account))->context();
            $this->source = 'SELECT r.id,m.sender,m.subject,r.preview,COALESCE(r.received_at,m.received_at) AS received_at,t.state,t.run_id
                FROM reviews r JOIN messages m ON m.id=r.message_id LEFT JOIN current_triage t ON t.review_id=r.id
                WHERE m.account_id=? AND r.decision IS NULL';
        }
    }

    private function query(string $sql, array $args = []): \PDOStatement
    {
        $params = [$this->account];
        if ($this->scan) {
            $params[] = $this->scan['revision'];
        }
        return $this->db->query('WITH q AS ('.$this->source.') '.$sql, [...$params, ...$args]);
    }

    public function candidates(): iterable
    {
        return $this->query("SELECT id,sender,COALESCE(state,'needs-triage') AS state,run_id FROM q");
    }

    public function stats(): array
    {
        $counts = array_fill_keys(['needs-triage', 'in-triage', 'needs-manual-triage'], 0);
        foreach ($this->query('SELECT state, COUNT(*) AS n FROM q GROUP BY state') as $row) {
            $counts[$row['state'] ?? 'needs-triage'] += $row['n'];
        }
        return ['open' => array_sum($counts), 'states' => $counts, 'queue' => $this->scan ? 'simulation' : 'quarantine'];
    }

    private function id(string $reference): int
    {
        [$context, $id] = array_pad(explode(':', $reference, 2), 2, '');
        if ($context !== $this->context || !preg_match('/^[0-9]+$/D', $id) || (int) $id < 1) {
            throw new LogicException('Invalid or expired message reference.');
        }
        return (int) $id;
    }

    public function batch(array $args, bool $single): array
    {
        if ($single) {
            $rows = $this->query('SELECT * FROM q WHERE id=?', [$this->id($args['message'])])->fetchAll();
            if (!$rows) {
                throw new LogicException('Message is no longer in the queue.');
            }
            $more = false;
        } else {
            $after = isset($args['after']) ? $this->id($args['after']) : 0;
            $limit = $args['limit'] ?? 20;
            $rows = $this->query(
                "SELECT * FROM q WHERE id>? AND COALESCE(state,'needs-triage')=? ORDER BY id LIMIT ?",
                [$after, $args['state'] ?? 'needs-triage', $limit + 1]
            )->fetchAll();
            $more = count($rows) > $limit;
            if ($more) {
                array_pop($rows);
            }
        }
        if ($rows && $this->scan) {
            $this->previews($rows);
        }
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'message' => $this->context.':'.$row['id'], 'sender' => $row['sender'],
                'state' => $row['state'] ?? 'needs-triage', 'received_at' => $row['received_at'],
                'subject' => mb_substr($row['subject'] ?? '', 0, 300), 'preview' => mb_substr($row['preview'] ?? '', 0, 480),
                'available' => $row['available'] ?? true,
            ];
        }
        return $single ? $items[0] : ['items' => $items, 'next' => $more ? end($items)['message'] : null];
    }

    private function previews(array &$rows): void
    {
        [$config, , $dry] = (new AccountSettings($this->db))->configuration($this->account, $this->scan['settings_revision']);
        if (!$dry) {
            throw new LogicException('Account changed.');
        }
        $server = new ImapServer($config->server, $config->imapPort, $config->emailAddress, $config->password);
        $client = $server->open($config->mailbox, true);
        try {
            if ($client->uidValidity !== $this->scan['validity']) {
                throw new LogicException('Folder changed.');
            }
            $parts = $client->unreadPreviews(array_column($rows, 'id'));
            foreach ($rows as &$row) {
                $id = $row['id'];
                $row['available'] = isset($parts[$id]);
                if ($row['available']) {
                    $detail = DryReviews::preview($row['sender'], $parts[$id]['header'], $parts[$id]);
                    $row = array_replace($row, $detail);
                }
            }
        } finally {
            $client->disconnect();
        }
    }

    public function history(string $sender): array
    {
        $address = new MailAddress($sender);
        $events = $this->db->query(
            'SELECT e.kind,e.verdict,e.created_at FROM events e JOIN messages m ON m.id=e.message_id
             WHERE e.account_id=? AND m.account_id=? AND m.sender=? ORDER BY e.id DESC LIMIT 20',
            [$this->account, $this->account, $address->value]
        )->fetchAll();
        $rule = (new Classifier((new SqliteRuleRepository($this->db, $this->account))->all()))->match($address);
        return ['sender' => $address->value, 'open' => $this->query('SELECT COUNT(*) FROM q WHERE sender=?', [$address->value])->fetchColumn(),
            'current_verdict' => $rule?->verdict->value, 'recent_events' => $events];
    }

    public function summary(string $domain): array
    {
        $domain = DomainRules::normalize($domain);
        $senders = [];
        foreach ($this->query('SELECT sender,COUNT(*) AS n FROM q WHERE sender IS NOT NULL GROUP BY sender ORDER BY n DESC,sender') as $row) {
            $host = substr(strrchr($row['sender'], '@'), 1);
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                $senders[] = $row;
            }
        }
        return ['domain' => $domain, 'messages' => array_sum(array_column($senders, 'n')), 'distinct_senders' => count($senders),
            'top_senders' => array_slice($senders, 0, 20)];
    }

    public function previewRule(string $pattern): array
    {
        $rule = str_contains($pattern, '@') ? Rule::sender(Verdict::Spam, new MailAddress($pattern)) : Rule::domain(Verdict::Spam, $pattern);
        $matcher = new RuleMatcher();
        $matcher->add($rule);
        $matches = $senders = 0;
        foreach ($this->query('SELECT sender,COUNT(*) AS n FROM q WHERE sender IS NOT NULL GROUP BY sender') as $row) {
            if ($matcher->match(new MailAddress($row['sender']))) {
                $matches += $row['n'];
                ++$senders;
            }
        }
        return ['pattern' => $pattern, 'matches' => $matches, 'distinct_senders' => $senders, 'broad' => $rule->isBroad()];
    }
}
