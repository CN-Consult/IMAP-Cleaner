<?php

namespace ImapCleaner\Storage;

use ImapCleaner\Classification\Classifier;
use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\RuleMatcher;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Mail\MailAddress;
use InvalidArgumentException;
use LogicException;

final readonly class RuleManager
{
    private SqliteRuleRepository $rules;

    public function __construct(private SqliteStore $db, private int $account)
    {
        $this->rules = new SqliteRuleRepository($db, $account);
    }

    private function rows(): array
    {
        return $this->db->query(
            "SELECT r.*,COALESCE((SELECT json_group_array(source) FROM rule_sources WHERE rule_id=r.id),'[]') AS sources
             FROM rules r WHERE r.account_id=? ORDER BY r.id DESC",
            [$this->account]
        )->fetchAll();
    }

    /** Load decision text only when opening a rule or its source run. */
    public function history(int $id, ?int $run = null): array
    {
        return $this->db->query(
            "SELECT d.spam_once,r.id AS run_id,r.client,r.mode,r.disabled_at,d.created_at,d.verdict,d.pattern,d.reason,d.original_rule_id,
                    substr(d.message,instr(d.message,':')+1) AS message_id
             FROM rule_sources s JOIN rules rule ON rule.id=s.rule_id
             JOIN mcp_runs r ON r.account_id=rule.account_id AND s.source='mcp:'||r.id
             JOIN mcp_decisions d ON d.run_id=r.id
             WHERE rule.id=? AND rule.account_id=? AND ".($run === null ? 'd.original_rule_id=?' : 'r.id=?').'
             ORDER BY r.id DESC,d.rowid',
            [$id, $this->account, $run ?? $id]
        )->fetchAll();
    }

    private function revision(array $rows): string
    {
        foreach ($rows as &$row) {
            unset($row['hits'], $row['last_hit']);
        }
        return hash('sha256', serialize([$this->account, $rows]));
    }

    /** Overlapping rules with different verdicts. Check only equal or broader patterns. */
    public function listing(): array
    {
        $rows = $this->rows();
        $revision = $this->revision($rows);
        return ['revision' => $revision, 'items' => self::withConflicts($rows)];
    }

    private static function withConflicts(array $rows): array
    {
        $index = $bySuffix = $globs = $globIndex = $positions = $parsed = [];
        foreach ($rows as $i => $row) {
            $rows[$i]['sources'] = json_decode($row['sources'], true, flags: JSON_THROW_ON_ERROR);
            $rows[$i]['conflicts'] = [];
            $isGlob = str_ends_with($row['scope'], '_glob');
            $rows[$i]['broad'] = ($isGlob || $row['scope'] === 'wildcard') && SqliteRuleRepository::hydrate($row)->isBroad();
            if ($row['enabled']) {
                $tld = substr(strrchr('.'.$row['value'], '.'), 1);
                if ($row['scope'] !== 'sender') {
                    $bySuffix[$tld][$row['verdict']][] = $i;
                }
                if ($isGlob) {
                    $globs[$i] = $tld;
                    $parsed[$i] = SqliteRuleRepository::hydrate($row);
                    ($globIndex[$row['verdict']] ??= new RuleMatcher())->add($parsed[$i]);
                    $positions[spl_object_id($parsed[$i])] = $i;
                } else {
                    $index[$row['scope']][$row['value']][] = $i;
                }
            }
        }
        foreach ($rows as $i => $row) {
            if (!$row['enabled'] || isset($globs[$i])) {
                continue;
            }
            $scope = $row['scope'];
            $domain = $row['value'];
            $others = $index[$scope][$domain];
            if ($scope === 'sender') {
                $sender = new MailAddress($domain);
                $domain = $sender->domain;
                foreach ($globIndex as $verdict => $matcher) {
                    if ($verdict !== $row['verdict']) {
                        foreach ($matcher->matches($sender) as $match) {
                            $others[] = $positions[spl_object_id($match)];
                        }
                    }
                }
                array_push($others, ...($index['domain'][$domain] ?? []));
            }
            while (($dot = strpos($domain, '.')) !== false) {
                $domain = substr($domain, $dot + 1);
                array_push($others, ...($index['wildcard'][$domain] ?? []));
            }
            foreach ($others as $j) {
                if ($rows[$j]['verdict'] === $row['verdict'] || ($scope === $rows[$j]['scope'] && $row['value'] === $rows[$j]['value'] && $j <= $i)) {
                    continue;
                }
                $rows[$i]['conflicts'][] = $rows[$j]['id'];
                $rows[$j]['conflicts'][] = $row['id'];
            }
        }
        foreach ($globs as $i => $tld) {
            $candidate = $parsed[$i]->glob;
            foreach ($bySuffix[$tld] as $verdict => $ids) {
                if ($verdict === $rows[$i]['verdict']) {
                    continue;
                }
                foreach ($ids as $j) {
                    if (isset($globs[$j]) && $j <= $i) {
                        continue;
                    }
                    if ($candidate->overlaps($parsed[$j] ??= SqliteRuleRepository::hydrate($rows[$j]))) {
                        $rows[$i]['conflicts'][] = $rows[$j]['id'];
                        $rows[$j]['conflicts'][] = $rows[$i]['id'];
                    }
                }
            }
        }
        return $rows;
    }

    private static function details(array $row): array
    {
        return [
            'id' => $row['id'], 'scope' => $row['scope'], 'verdict' => $row['verdict'],
            'pattern' => ($row['scope'] === 'wildcard' ? '*.' : '').$row['value'],
            'enabled' => (bool) $row['enabled'],
        ];
    }

    /** Preview the same overlap check as submit, without inserting a rule. */
    public function conflicts(Rule $candidate): array
    {
        $rows = $this->rows();
        $rows[] = ['id' => 0, 'enabled' => 1, 'scope' => $candidate->scope->value,
            'value' => $candidate->value, 'verdict' => $candidate->verdict->value, 'sources' => '[]'];
        $rows = self::withConflicts($rows);
        $ids = array_flip(array_pop($rows)['conflicts']);
        $conflicts = [];
        foreach ($rows as $row) {
            if (isset($ids[$row['id']])) {
                $conflicts[] = self::details($row) + ['type' => 'overlap'];
            } elseif ($row['scope'] === $candidate->scope->value && $row['value'] === $candidate->value
                && $row['verdict'] === $candidate->verdict->value) {
                $conflicts[] = self::details($row) + ['type' => 'duplicate'];
            }
        }
        return $conflicts;
    }

    private static function address(string $address): MailAddress
    {
        $sender = new MailAddress(trim($address));
        if (!filter_var($sender->value, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE)) {
            throw new InvalidArgumentException('Enter a valid sender address.');
        }
        return $sender;
    }

    public function test(string $address): array
    {
        $rows = $this->rows();
        return ['matches' => array_column(self::matching($rows, self::address($address)), 'id'), 'revision' => $this->revision($rows)];
    }

    public function matchingHistory(MailAddress $sender): array
    {
        $result = [];
        foreach (self::matching($this->rows(), $sender) as $row) {
            $history = $this->history($row['id']);
            $result[] = self::details($row) + [
                'sources' => json_decode($row['sources'], true, flags: JSON_THROW_ON_ERROR),
                'created_at' => $row['created_at'], 'creator' => $history[0]['client'] ?? null,
                'decisions' => array_map(static fn ($item) => array_intersect_key($item, array_flip([
                    'run_id', 'client', 'created_at', 'pattern', 'verdict', 'reason',
                ])), $history),
            ];
        }
        return $result;
    }

    private static function matching(array $rows, MailAddress $sender): array
    {
        $rules = $ids = [];
        foreach ($rows as $row) {
            if ($row['enabled']) {
                $rule = SqliteRuleRepository::hydrate($row);
                $rules[] = $rule;
                $ids[spl_object_id($rule)] = $row;
            }
        }
        $matches = [];
        foreach ((new Classifier($rules))->matches($sender) as $match) {
            $matches[] = $ids[spl_object_id($match)];
        }
        return $matches;
    }

    public static function inspect(array $data): array
    {
        $rule = self::parse($data);
        return ['broad' => $rule->isBroad(), 'value' => $rule->value];
    }

    public static function parse(array $data): Rule
    {
        $verdict = Verdict::tryFrom($data['verdict'] ?? '');
        if (!$verdict || $verdict === Verdict::Review) {
            throw new InvalidArgumentException('Select a list.');
        }
        $value = trim($data['value'] ?? '');
        if (in_array($data['scope'] ?? '', ['address_glob','domain_glob'], true)) {
            $rule = Rule::glob($verdict, $value);
            if ($rule->scope->value !== $data['scope']) {
                throw new InvalidArgumentException('Choose the correct glob type for this pattern.');
            }
            return $rule;
        }
        return match ($data['scope'] ?? '') {
            'sender' => Rule::sender($verdict, self::address($value)),
            'domain' => str_starts_with($value, '*') ? throw new InvalidArgumentException('Select wildcard for this pattern.') : Rule::domain($verdict, $value),
            'wildcard' => Rule::domain($verdict, str_starts_with($value, '*.') ? $value : '*.'.$value),
            default => throw new InvalidArgumentException('Select a rule type.'),
        };
    }

    private static function comment(array $data): string
    {
        $text = $data['comment'] ?? '';
        if (!is_string($text) || mb_strlen($text) > 1000 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $text)) {
            throw new InvalidArgumentException('Use a comment of up to 1000 characters.');
        }
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }

    private static function name(array $data): string
    {
        $name = trim($data['display_name'] ?? '');
        if (mb_strlen($name) > 500 || !mb_check_encoding($name) || preg_match('/[\x00-\x1f]/', $name)) {
            throw new InvalidArgumentException('Invalid display name.');
        }
        return $name;
    }

    /** All changes are scoped to one account and one reviewed configuration snapshot. */
    public function transfer(array $data, ?array $upload, ?string $token): array
    {
        $entries = $this->readUpload($data, $upload);
        $rows = $this->rows();
        $revision = $this->revision($rows);
        $expected = hash('sha256', serialize([$revision, $entries]));
        if ($token !== null) {
            if (!hash_equals($expected, $token)) {
                throw new LogicException('Rules changed. Preview the file again.');
            }
            return ['added' => $this->change(['action' => 'import', 'revision' => $revision] + $data, $upload)];
        }
        $seen = [];
        foreach ($rows as $row) {
            $seen[$row['verdict']][$row['scope']][$row['value']] = true;
        }
        $items = [];
        $added = 0;
        foreach ($entries as [$rule]) {
            $verdict = $rule->verdict->value;
            $scope = $rule->scope->value;
            $value = $rule->value;
            $skip = isset($seen[$verdict][$scope][$value]);
            $seen[$verdict][$scope][$value] = true;
            $added += (int) !$skip;
            $items[] = compact('verdict', 'scope', 'value', 'skip') + ['broad' => $rule->isBroad()];
        }
        return ['token' => $expected, 'rows' => $items, 'added' => $added];
    }

    public function change(array $data, ?array $upload = null): int
    {
        $entries = ($data['action'] ?? '') === 'import' ? $this->readUpload($data, $upload) : null;
        return $this->db->transaction(function () use ($data, $entries) {
            $rows = $this->rows();
            if (($data['revision'] ?? null) !== $this->revision($rows)) {
                throw new LogicException('Rules changed. Refresh the list and try again.');
            }
            if ($entries !== null) {
                $added = 0;
                foreach ($entries as $entry) {
                    $added += (int) $this->rules->import(...$entry);
                }
                return $added;
            }
            $action = $data['action'] ?? '';
            if ($action === 'create') {
                if (!$this->rules->import(self::parse($data), self::name($data), 'web', comment: self::comment($data))) {
                    throw new InvalidArgumentException('This rule already exists.');
                }
                return 1;
            }
            $row = array_find($rows, static fn ($row) => $row['id'] === ($data['id'] ?? null));
            if (!$row) {
                throw new InvalidArgumentException('Unknown rule.');
            }
            $key = [$row['id'], $this->account];
            if ($action === 'delete') {
                $this->db->query('DELETE FROM rules WHERE id=? AND account_id=?', $key);
            } elseif ($action === 'toggle') {
                $this->db->query('UPDATE rules SET enabled=1-enabled WHERE id=? AND account_id=?', $key);
            } elseif ($action === 'edit') {
                $rule = self::parse($data);
                $reset = $rule != SqliteRuleRepository::hydrate($row) ? 1 : 0;
                $comment = self::comment($data + ['comment' => $row['comment']]);
                $name = self::name($data);
                // Annotating a rule alone must not detach it from its MCP run.
                if (!$reset && $name === $row['display_name']) {
                    $this->db->query('UPDATE rules SET comment=? WHERE id=? AND account_id=?', [$comment, ...$key]);
                    return 1;
                }
                $result = $this->db->query(
                    'UPDATE OR IGNORE rules SET verdict=?,scope=?,value=?,display_name=?,comment=?,
                     hits=CASE WHEN CAST(? AS INTEGER)=1 THEN 0 ELSE hits END,last_hit=CASE WHEN CAST(? AS INTEGER)=1 THEN NULL ELSE last_hit END
                     WHERE id=? AND account_id=?',
                    [$rule->verdict->value, $rule->scope->value, $rule->value, $name, $comment, $reset, $reset, ...$key]
                );
                if (!$result->rowCount()) {
                    throw new InvalidArgumentException('This rule already exists.');
                }
                $this->db->query("INSERT OR IGNORE INTO rule_sources(rule_id,source) VALUES(?,'web')", [$row['id']]);
            } else {
                throw new InvalidArgumentException('Unknown action.');
            }
            return 1;
        });
    }

    private function readUpload(array $data, ?array $file): array
    {
        if (!$file || $file['error'] !== UPLOAD_ERR_OK || $file['size'] > 2 * 1024 * 1024 || !is_uploaded_file($file['tmp_name'])) {
            throw new InvalidArgumentException('Choose a file up to 2 MB.');
        }
        $path = $file['tmp_name'];
        $filename = basename($file['name']);
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $entries = [];
        if ($ext === 'json') {
            $items = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($items) || !array_is_list($items)) {
                throw new InvalidArgumentException('Expected an exported rule list.');
            }
            foreach ($items as $item) {
                if (!in_array($item['enabled'] ?? null, [0, 1], true)) {
                    throw new InvalidArgumentException('Invalid rule status.');
                }
                $entries[] = [self::parse($item), self::name($item), 'import:'.$filename, (bool) $item['enabled'], self::comment($item)];
            }
        } else {
            $reader = match ($ext) {
                'vcf' => new VcfReader(),
                'domains', 'list', 'globs' => new ListReader(),
                default => throw new InvalidArgumentException('Choose .list, .domains, .globs, .vcf or .json.'),
            };
            foreach ($reader->readAddressesFrom($path) as $value => $name) {
                $scope = $ext === 'domains' ? (str_starts_with($value, '*.') ? 'wildcard' : 'domain') : 'sender';
                if ($ext === 'globs') {
                    $scope = str_contains($value, '@') ? 'address_glob' : 'domain_glob';
                }
                $rule = self::parse(['verdict' => $data['verdict'] ?? '', 'scope' => $scope, 'value' => $value]);
                $display = $scope === 'sender' ? self::name(['display_name' => $name]) : '';
                $entries[] = [$rule, $display, ($ext === 'vcf' ? 'vcf:' : 'import:').$filename];
            }
        }
        if (!$entries) {
            throw new InvalidArgumentException('No rules found in file.');
        }
        return $entries;
    }
}
