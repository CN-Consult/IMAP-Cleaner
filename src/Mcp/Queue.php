<?php

namespace ImapCleaner\Mcp;

use ImapCleaner\Classification\Campaigns;
use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\RuleMatcher;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Imap\ImapServer;
use ImapCleaner\Mail\AuthenticationResults;
use ImapCleaner\Mail\DomainRules;
use ImapCleaner\Mail\MailAddress;
use ImapCleaner\Mail\SpamFlag;
use ImapCleaner\Storage\AccountSettings;
use ImapCleaner\Storage\DryReviews;
use ImapCleaner\Storage\ReviewRepository;
use ImapCleaner\Storage\RuleManager;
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
            $this->source = 'SELECT r.id,r.sender_issue,m.uid,m.uid_validity,m.folder,m.sender,m.subject,r.preview,COALESCE(r.received_at,m.received_at) AS received_at,t.state,t.run_id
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
        $auth = AuthenticationResults::forAccount($this->account);
        if ($rows && $this->scan) {
            $this->previews($rows, $auth);
        } elseif ($rows) {
            $this->quarantineHeaders($rows, $auth);
        }
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'message' => $this->context.':'.$row['id'], 'sender' => $row['sender'],
                'state' => $row['state'] ?? 'needs-triage', 'received_at' => $row['received_at'],
                'subject' => mb_substr($row['subject'] ?? '', 0, 300), 'preview' => mb_substr($row['preview'] ?? '', 0, 480),
                'available' => $row['available'] ?? true,
                'sender_issue' => $row['sender_issue'] ?? null,
                'x_spam_flag' => $row['x_spam_flag'] ?? 'unavailable',
                'authentication' => $row['authentication'] ?? $auth->inspect(null),
            ];
        }
        return $single ? $items[0] : ['items' => $items, 'next' => $more ? end($items)['message'] : null];
    }

    /** Optional enrichment must not prevent access to stored quarantine previews. */
    private function quarantineHeaders(array &$rows, AuthenticationResults $auth): void
    {
        try {
            $revision = $this->db->query('SELECT revision FROM account_settings WHERE account_id=?', [$this->account])->fetchColumn();
            [$config, , $dry] = (new AccountSettings($this->db))->configuration($this->account, $revision);
            if ($dry) {
                return;
            }
            $folder = $config->probablySpamTargetFolder;
            $server = new ImapServer($config->server, $config->imapPort, $config->emailAddress, $config->password);
            $client = $server->open($folder, true);
            try {
                $valid = array_filter($rows, static fn ($row) => $row['folder'] === $folder && $row['uid_validity'] === $client->uidValidity);
                $headers = $client->readHeaders(array_column($valid, 'uid'));
                foreach ($valid as $index => $row) {
                    $header = $headers[$row['uid']] ?? null;
                    $rows[$index]['authentication'] = $auth->inspect($header);
                    $rows[$index]['x_spam_flag'] = SpamFlag::inspect($header);
                }
            } finally {
                $client->disconnect();
            }
        } catch (\Exception) {
            // Missing credentials, stale settings or IMAP outage. Keep the unavailable status.
        }
    }

    private function previews(array &$rows, AuthenticationResults $auth): void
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
                    $row['x_spam_flag'] = SpamFlag::inspect($parts[$id]['header']);
                    $row['authentication'] = $auth->inspect($parts[$id]['header']);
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
        $rules = (new RuleManager($this->db, $this->account))->matchingHistory($address);
        return ['sender' => $address->value, 'open' => $this->query('SELECT COUNT(*) FROM q WHERE sender=?', [$address->value])->fetchColumn(),
            'current_verdict' => $rules[0]['verdict'] ?? null, 'effective_rule' => $rules[0] ?? null,
            'other_matches' => array_slice($rules, 1), 'recent_events' => $events];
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

    /** Retained classification events count distinct messages, not repeated log entries. */
    private function retained(): array
    {
        return $this->db->query(
            "SELECT m.sender,COUNT(DISTINCT m.id) FROM messages m JOIN events e ON e.message_id=m.id
             WHERE m.account_id=? AND e.account_id=? AND e.kind='classification' AND m.sender IS NOT NULL GROUP BY m.sender",
            [$this->account, $this->account]
        )->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    private function cached(): array
    {
        return $this->db->query(
            'SELECT c.sender,COUNT(*) FROM scan_cache c JOIN account_settings a ON a.account_id=c.account_id AND a.mailbox=c.folder
             WHERE c.account_id=? AND c.sender IS NOT NULL GROUP BY c.sender',
            [$this->account]
        )->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    public function campaigns(int $limit): array
    {
        $open = $this->query('SELECT sender,COUNT(*) FROM q WHERE sender IS NOT NULL GROUP BY sender')->fetchAll(\PDO::FETCH_KEY_PAIR);
        return ['open' => Campaigns::find($open, $limit), 'retained' => Campaigns::find($this->retained(), $limit),
            'cached' => Campaigns::find($this->cached(), $limit)];
    }

    /** Evidence for narrower matches does not prove equivalence. Never remove source rules. */
    public function consolidations(int $limit): array
    {
        $observed = [];
        foreach ($this->cached() + $this->retained() as $sender => $_) {
            $observed[substr(strrchr($sender, '@'), 1)][] = $sender;
        }
        $groups = $existing = [];
        foreach ($this->db->query('SELECT id,scope,value,verdict FROM rules WHERE enabled=1 AND account_id=?', [$this->account]) as $row) {
            $value = $row['value'];
            $list = $row['verdict'];
            if (in_array($row['scope'], ['sender','domain'], true)) {
                $groups[$list][$value][] = $row['id'];
                if ($row['scope'] === 'domain') {
                    foreach ($observed[$value] ?? [] as $sender) {
                        $groups[$list][$sender][] = $row['id'];
                    }
                }
            } else {
                $existing[$list][$row['scope']][$value] = true;
            }
        }
        $suggestions = [];
        foreach ($groups as $list => $entries) {
            $matcher = new RuleMatcher();
            $found = [];
            foreach (Campaigns::find(array_fill_keys(array_keys($entries), 1), $limit, 2) as $item) {
                $rule = Rule::pattern(Verdict::from($list), $item['pattern']);
                if (!isset($existing[$list][$rule->scope->value][$rule->value])) {
                    $matcher->add($rule);
                    $found[$rule->value] = $item;
                }
            }
            $ids = [];
            foreach ($entries as $entry => $sources) {
                $domain = !str_contains($entry, '@');
                foreach ($matcher->matches(new MailAddress($domain ? 'sample@'.$entry : $entry)) as $rule) {
                    if (!$domain || !$rule->glob?->local) {
                        foreach ($sources as $id) {
                            $ids[$rule->value][$id] = true;
                        }
                    }
                }
            }
            foreach ($ids as $value => $sources) {
                if (count($sources) >= 2) {
                    $item = $found[$value];
                    $suggestions[] = ['verdict' => $list, 'pattern' => $item['pattern'], 'scope' => $item['scope'],
                        'rule_count' => count($sources), 'rule_ids' => array_slice(array_keys($sources), 0, 50),
                        'examples' => $item['examples']];
                }
            }
        }
        usort($suggestions, static fn ($a, $b) => $b['rule_count'] <=> $a['rule_count']);
        return ['suggestions' => array_slice($suggestions, 0, $limit),
            'warning' => 'Candidates can widen or narrow coverage. Check exceptions and original rules individually.'];
    }

    public function previewRule(string $pattern, string $verdict = 'black', ?int $run = null, bool $includePreviews = false): array
    {
        $list = Verdict::from($verdict);
        $rule = Rule::pattern($list, $pattern);
        return $this->previewCandidate($rule, $run, $includePreviews);
    }

    public function previewCandidate(Rule $rule, ?int $run = null, bool $includePreviews = false): array
    {
        $pattern = ($rule->scope->value === 'wildcard' ? '*.' : '').$rule->value;
        $verdict = $rule->verdict->value;
        $matcher = new RuleMatcher();
        $matcher->add($rule);
        $matches = $manual = $reserved = 0;
        $senders = $domains = $examples = [];
        foreach ($this->candidates() as $row) {
            if (!$row['sender'] || !$matcher->match($address = new MailAddress($row['sender']))) {
                continue;
            }
            ++$matches;
            if (count($examples) < 5 && !isset($domains[$address->domain])) {
                $examples[] = ['message' => $this->context.':'.$row['id'], 'sender' => $row['sender']];
            }
            $domains[$address->domain] = true;
            $senders[$row['sender']] = true;
            if ($row['run_id'] !== null) {
                $reserved += (int) ($row['run_id'] !== $run);
            } elseif ($row['state'] !== 'needs-triage') {
                ++$manual;
            }
        }
        $history = 0;
        foreach ($this->retained() as $sender => $count) {
            if ($matcher->match(new MailAddress($sender))) {
                $history += $count;
            }
        }
        if ($includePreviews && $examples) {
            $ids = array_map(fn ($item) => $this->id($item['message']), $examples);
            $rows = $this->query('SELECT * FROM q WHERE id IN (SELECT value FROM json_each(?))', [json_encode($ids, JSON_THROW_ON_ERROR)])->fetchAll();
            if ($this->scan) {
                $this->previews($rows, AuthenticationResults::forAccount($this->account));
            }
            $details = array_column($rows, null, 'id');
            foreach ($ids as $i => $id) {
                $examples[$i]['subject'] = mb_substr($details[$id]['subject'] ?? '', 0, 300);
                $examples[$i]['preview'] = mb_substr($details[$id]['preview'] ?? '', 0, 480);
            }
        }
        $rules = (new RuleManager($this->db, $this->account))->conflicts($rule);
        return ['pattern' => $pattern, 'verdict' => $verdict, 'matches' => $matches,
            'distinct_domains' => count($domains), 'examples' => $examples, 'retained_matches' => $history,
            'scope' => $rule->scope->value, 'distinct_senders' => count($senders), 'broad' => $rule->isBroad(),
            'has_conflicts' => (bool) ($rules || $manual || $reserved),
            'conflicts' => ['manual' => $manual, 'other_reservations' => $reserved, 'rules' => $rules]];
    }
}
