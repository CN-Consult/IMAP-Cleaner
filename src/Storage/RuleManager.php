<?php

namespace ImapCleaner\Storage;

use ImapCleaner\Classification\Classifier;
use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\RuleScope;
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
        $index = [];
        foreach ($rows as $i => $row) {
            $rows[$i]['sources'] = json_decode($row['sources'], true, flags: JSON_THROW_ON_ERROR);
            $rows[$i]['conflicts'] = [];
            $rows[$i]['broad'] = $row['scope'] === 'wildcard' && SqliteRuleRepository::hydrate($row)->isBroad();
            if ($row['enabled']) {
                $index[$row['scope']][$row['value']][] = $i;
            }
        }
        foreach ($rows as $i => $row) {
            if (!$row['enabled']) {
                continue;
            }
            $scope = $row['scope'];
            $domain = $row['value'];
            $others = $index[$scope][$domain];
            if ($scope === 'sender') {
                $domain = (new MailAddress($domain))->domain;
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
        return ['revision' => $revision, 'items' => $rows];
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
        $sender = self::address($address);
        $rules = $ids = [];
        $rows = $this->rows();
        foreach ($rows as $row) {
            if ($row['enabled']) {
                $rule = SqliteRuleRepository::hydrate($row);
                $rules[] = $rule;
                $ids[spl_object_id($rule)] = $row['id'];
            }
        }
        $matches = [];
        foreach ((new Classifier($rules))->matches($sender) as $match) {
            $matches[] = $ids[spl_object_id($match)];
        }
        return ['matches' => $matches, 'revision' => $this->revision($rows)];
    }

    public static function inspect(array $data): array
    {
        $rule = self::parse($data);
        return ['broad' => $rule->isBroad(), 'value' => $rule->value];
    }

    private static function parse(array $data): Rule
    {
        $verdict = Verdict::tryFrom($data['verdict'] ?? '');
        if (!$verdict || $verdict === Verdict::Review) {
            throw new InvalidArgumentException('Select a list.');
        }
        $value = trim($data['value'] ?? '');
        return match ($data['scope'] ?? '') {
            'sender' => Rule::sender($verdict, self::address($value)),
            'domain' => str_starts_with($value, '*') ? throw new InvalidArgumentException('Select wildcard for this pattern.') : Rule::domain($verdict, $value),
            'wildcard' => Rule::domain($verdict, str_starts_with($value, '*.') ? $value : '*.'.$value),
            default => throw new InvalidArgumentException('Select a rule type.'),
        };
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
                if (!$this->rules->import(self::parse($data), self::name($data), 'web')) {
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
                $result = $this->db->query(
                    'UPDATE OR IGNORE rules SET verdict=?,scope=?,value=?,display_name=?,
                     hits=CASE WHEN CAST(? AS INTEGER)=1 THEN 0 ELSE hits END,last_hit=CASE WHEN CAST(? AS INTEGER)=1 THEN NULL ELSE last_hit END
                     WHERE id=? AND account_id=?',
                    [$rule->verdict->value, $rule->scope->value, $rule->value, self::name($data), $reset, $reset, ...$key]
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
                $entries[] = [self::parse($item), self::name($item), 'import:'.$filename, (bool) $item['enabled']];
            }
        } else {
            $reader = match ($ext) {
                'vcf' => new VcfReader(),
                'domains', 'list' => new ListReader(),
                default => throw new InvalidArgumentException('Choose .list, .domains, .vcf or .json.'),
            };
            foreach ($reader->readAddressesFrom($path) as $value => $name) {
                $scope = $ext === 'domains' ? (str_starts_with($value, '*.') ? 'wildcard' : 'domain') : 'sender';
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
