<?php

namespace ImapCleaner\Mcp;

use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\RuleMatcher;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Mail\MailAddress;
use ImapCleaner\Storage\DryReviews;
use ImapCleaner\Storage\ReviewRepository;
use ImapCleaner\Storage\RuleManager;
use ImapCleaner\Storage\SqliteRuleRepository;
use ImapCleaner\Storage\SqliteStore;

/** All validation and writes share a single BEGIN IMMEDIATE. Never do IMAP I/O here. */
final readonly class Triage
{
    private Queue $queue;
    private array $permissions;
    private array $rows;
    private string $actor;
    private string $mode;

    public function __construct(private SqliteStore $db, private int $account, private int $key)
    {
        $access = new Access($db);
        $grant = array_find($access->accounts($key), fn ($row) => $row['id'] === $account);
        if (!$access->enabled() || !$grant || !$grant['permissions'] || $grant['mode'] === 'paused') {
            throw new TriageException('Write access unavailable.');
        }
        $this->permissions = $grant['permissions'];
        $this->mode = $grant['mode'];
        $this->actor = $db->query('SELECT name FROM mcp_keys WHERE id=?', [$key])->fetchColumn();
        $this->queue = new Queue($db, $account, $this->mode === 'dry');
        $rows = [];
        foreach ($this->queue->candidates() as $row) {
            $rows[$this->queue->context.':'.$row['id']] = $row;
        }
        $this->rows = $rows;
    }

    private function record(int $id, int $run, ?string $reason): void
    {
        $scan = $this->queue->scan;
        $mailbox = $scan ? $this->db->query('SELECT mailbox FROM account_settings WHERE account_id=?', [$this->account])->fetchColumn() : null;
        $this->db->query(
            'INSERT OR REPLACE INTO review_triage(account_id,review_id,folder,validity,uid,state,reason,actor,run_id)
             VALUES(?,?,?,?,?,?,?,?,?)',
            [$this->account, $scan ? null : $id, $mailbox, $scan['validity'] ?? null, $scan ? $id : null,
                $reason === null ? 'in-triage' : 'needs-manual-triage', $reason ?? '', "MCP #$run · ".$this->actor, $reason === null ? $run : null]
        );
    }

    public function reserve(array $batch): array
    {
        $items = [];
        foreach ($batch['items'] as $item) {
            $row = $this->rows[$item['message']] ?? null;
            if ($item['available'] && $row && $row['state'] === 'needs-triage' && $row['sender'] === $item['sender']) {
                $item['state'] = 'in-triage';
                $items[] = $item;
            }
        }
        if (!$items) {
            return ['run_id' => null, 'items' => [], 'next' => $batch['next']];
        }
        $run = $this->db->query(
            'INSERT INTO mcp_runs(account_id,key_id,client,mode,reserved) VALUES(?,?,?,?,?) RETURNING id,expires_at',
            [$this->account, $this->key, $this->actor, $this->mode, count($items)]
        )->fetch();
        foreach ($items as $item) {
            $this->record($this->rows[$item['message']]['id'], $run['id'], null);
        }
        return ['run_id' => $run['id'], 'expires_utc' => $run['expires_at'], 'items' => $items, 'next' => $batch['next']];
    }

    private function rule(array $decision, ?string $sender): Rule
    {
        $pattern = $decision['pattern'];
        $verdict = Verdict::from($decision['verdict']);
        $rule = Rule::pattern($verdict, $pattern);
        $permission = $verdict->value.':';
        $match = new RuleMatcher();
        $match->add($rule);
        if (!$sender || !$match->match(new MailAddress($sender)) || !in_array($permission.$rule->scope->value, $this->permissions, true)) {
            throw new TriageException('Pattern must match the sender and have a granted scope.');
        }
        if ($rule->isBroad() && (!in_array($permission.'broad', $this->permissions, true) || empty($decision['confirm_broad']))) {
            throw new TriageException('Broad wildcard needs separate permission and confirmation.');
        }
        return $rule;
    }

    public function submit(int $run, array $decisions): array
    {
        if (!$this->db->query('SELECT 1 FROM mcp_runs WHERE id=? AND key_id=? AND account_id=? AND disabled_at IS NULL AND expires_at>CURRENT_TIMESTAMP', [$run, $this->key, $this->account])->fetchColumn()) {
            throw new TriageException('Reservation unavailable or expired.');
        }
        $repository = new SqliteRuleRepository($this->db, $this->account);
        $matcher = new RuleMatcher();
        $rules = $manual = $seen = $once = [];
        foreach ($decisions as $decision) {
            $ref = $decision['message'];
            $row = $this->rows[$ref] ?? null;
            if (!$row || $row['run_id'] !== $run || isset($seen[$ref])) {
                throw new TriageException('Message is not reserved by this run or was repeated.');
            }
            $seen[$ref] = true;
            $reason = trim($decision['reason']);
            if ($reason === '' || mb_strlen($reason) > 500) {
                throw new TriageException('Provide a short reason.');
            }
            $pattern = $decision['pattern'] ?? null;
            $ruleId = null;
            $single = ($decision['action'] ?? null) === 'spam_once';
            if ($single) {
                if ($pattern !== null || isset($decision['verdict']) || !in_array('spam_once', $this->permissions, true)) {
                    throw new TriageException('Spam once requires a separate permission and no rule.');
                }
                $once[$row['id']] = true;
            } elseif ($pattern === null) {
                if (!in_array('manual', $this->permissions, true)) {
                    throw new TriageException('Manual triage permission required.');
                }
                $manual[$ref] = $reason;
            } else {
                $rule = $this->rule($decision, $row['sender']);
                $pattern = ($rule->scope->value === 'wildcard' ? '*.' : '').$rule->value;
                $identity = $rule->verdict->value.':'.$pattern;
                if (!isset($rules[$identity])) {
                    if (!$repository->import($rule, '', "mcp:$run")) {
                        throw new TriageException('Rule already exists, possibly disabled.');
                    }
                    $rules[$identity] = $this->db->query("SELECT id FROM rules WHERE account_id=? AND verdict=? AND scope=? AND value=?", [$this->account, $rule->verdict->value, $rule->scope->value, $rule->value])->fetchColumn();
                    $matcher->add($rule);
                }
                $ruleId = $rules[$identity];
            }
            $this->db->query('INSERT INTO mcp_decisions(run_id,message,reason,pattern,rule_id,original_rule_id,verdict,spam_once) VALUES(?,?,?,?,?,?,?,?)', [$run, $ref, $reason, $pattern, $ruleId, $ruleId, $single ? 'black' : ($decision['verdict'] ?? null), (int) $single]);
        }
        $affected = [];
        if ($rules) {
            $ids = array_flip($rules);
            foreach ((new RuleManager($this->db, $this->account))->listing()['items'] as $item) {
                if (isset($ids[$item['id']]) && $item['conflicts']) {
                    throw new TriageException('Overlapping rules have different verdicts.');
                }
            }
            foreach ($this->rows as $ref => $row) {
                if (!$row['sender'] || !$matcher->match(new MailAddress($row['sender']))) {
                    continue;
                }
                if (isset($once[$row['id']]) || isset($manual[$ref]) || ($row['state'] !== 'needs-triage' && $row['run_id'] !== $run)) {
                    throw new TriageException('Pattern includes a single-message, manual or separately reserved case.');
                }
                $affected[$row['id']] = true;
            }
        }
        if ($once || $affected) {
            if ($this->queue->scan) {
                $dry = new DryReviews($this->db, $this->account);
                foreach ($once as $uid => $_) {
                    $dry->saveSingle($uid, $this->queue->scan['validity'], Verdict::Spam, $run);
                }
                $dry->removeMatches($this->queue->scan, array_keys($affected + $once));
                $this->db->query('DELETE FROM review_triage WHERE run_id=? AND uid IN (SELECT value FROM json_each(?))', [$run, json_encode(array_keys($affected), JSON_THROW_ON_ERROR)]);
            } else {
                $reviews = new ReviewRepository($this->db, $this->account);
                foreach ($once as $id => $_) {
                    $reviews->spamOnce($id, $run);
                }
                if ($affected) {
                    $reviews->applyRules($affected);
                }
            }
        }
        foreach ($manual as $ref => $reason) {
            $this->record($this->rows[$ref]['id'], $run, $reason);
        }
        $this->db->query('UPDATE mcp_runs SET matched=matched+? WHERE id=?', [count($affected), $run]);
        return ['run_id' => $run, 'rules_created' => count($rules), 'matched' => count($affected), 'manual' => count($manual), 'spam_once' => count($once)];
    }
}
