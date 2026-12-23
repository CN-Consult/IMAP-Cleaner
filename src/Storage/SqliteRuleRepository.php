<?php

namespace ImapCleaner\Storage;

use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\RuleScope;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Mail\MailAddress;

final readonly class SqliteRuleRepository implements RuleRepository
{
    public function __construct(private SqliteStore $db, private int $account)
    {
    }

    public function all(): iterable
    {
        foreach ($this->db->query('SELECT * FROM rules WHERE account_id = ?', [$this->account]) as $row) {
            yield self::hydrate($row);
        }
    }

    private static function hydrate(array $row): Rule
    {
        $verdict = Verdict::from($row['verdict']);
        return match (RuleScope::from($row['scope'])) {
            RuleScope::Sender => Rule::sender($verdict, new MailAddress($row['value'])),
            RuleScope::Domain => Rule::domain($verdict, $row['value']),
            RuleScope::Wildcard => Rule::domain($verdict, '*.'.$row['value']),
        };
    }

    public function save(Rule $rule, string $displayName): void
    {
        $this->db->transaction(fn () => $this->import($rule, $displayName, 'cli'));
    }

    public function import(Rule $rule, string $name, string $source): void
    {
        $key = [$this->account, $rule->verdict->value, $rule->scope->value, $rule->value];
        $this->db->query(
            'INSERT INTO rules(account_id,verdict,scope,value,display_name) VALUES(?,?,?,?,?) ON CONFLICT DO NOTHING',
            [...$key, $name]
        );
        $this->db->query(
            'INSERT INTO rule_sources(rule_id,source) SELECT id,? FROM rules
             WHERE account_id=? AND verdict=? AND scope=? AND value=? ON CONFLICT DO NOTHING',
            [$source, ...$key]
        );
    }

    public function export(string $directory): void
    {
        if (file_exists($directory) || !mkdir($directory, 0700)) {
            throw new \RuntimeException('Choose a new export directory');
        }
        foreach (['whitelist', 'graylist', 'blacklist'] as $list) {
            mkdir("$directory/$list", 0700);
        }
        $files = new FileRuleRepository("$directory/whitelist", "$directory/graylist", "$directory/blacklist");
        foreach ($this->db->query('SELECT * FROM rules WHERE account_id=? ORDER BY id', [$this->account]) as $row) {
            $files->save(self::hydrate($row), $row['display_name']);
        }
    }
}
