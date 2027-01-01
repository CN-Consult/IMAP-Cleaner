<?php

namespace ImapCleaner\Classification;

use ImapCleaner\Mail\MailAddress;

/** Exact and suffix lookups plus buckets for glob candidates with a shared literal edge. */
final class RuleMatcher
{
    private array $index = [];
    private array $globs = [];

    public function add(Rule $rule): void
    {
        if ($glob = $rule->glob) {
            $labels = $glob->labels;
            $tld = array_pop($labels);
            // Use the longest literal edge as a lookup key, even within a busy TLD.
            $fields = ['d' => implode('.', $labels), 'l' => $glob->local ?? ''];
            $key = 'd';
            $literal = '';
            foreach ($fields as $field => $mask) {
                foreach ([$field => $mask, strtoupper($field) => strrev($mask)] as $side => $text) {
                    $prefix = substr($text, 0, strcspn($text, '*?'));
                    if (strlen($prefix) > strlen($literal)) {
                        $literal = $prefix;
                        $key = $side;
                    }
                }
            }
            $this->globs[$tld][count($labels)][$key][strlen($literal)][$literal][$rule->value] = $rule;
            return;
        }
        $this->index[$rule->scope->value][$rule->value] = $rule;
    }

    private static function rank(Rule $rule): array
    {
        return [$rule->scope->value, -strlen(str_replace(['*','?'], '', $rule->value)), substr_count($rule->value, '*'), $rule->value];
    }

    public function match(MailAddress $address): ?Rule
    {
        foreach ($this->matches($address) as $rule) {
            return $rule;
        }
        return null;
    }

    /** @return iterable<Rule> */
    public function matches(MailAddress $address): iterable
    {
        $domain = $address->domain;
        if ($sender = $this->index[RuleScope::Sender->value][$address->value] ?? null) {
            yield $sender;
        }
        if ($exact = $this->index[RuleScope::Domain->value][$domain] ?? null) {
            yield $exact;
        }
        if ($this->globs) {
            $labels = explode('.', $domain);
            $last = count($labels) - 1;
            $bucket = $this->globs[$labels[$last]][$last] ?? [];
            $hits = [];
            foreach ($bucket as $side => $lengths) {
                $text = strtolower($side) === 'l' ? $address->local : substr($domain, 0, -strlen($labels[$last]) - 1);
                if (strtoupper($side) === $side) {
                    $text = strrev($text);
                }
                foreach ($lengths as $length => $entries) {
                    foreach ($entries[substr($text, 0, $length)] ?? [] as $rule) {
                        if ($rule->glob->matches($address->local, $labels)) {
                            $hits[] = $rule;
                        }
                    }
                }
            }
            usort($hits, static fn (Rule $a, Rule $b) => self::rank($a) <=> self::rank($b));
            yield from $hits;
        }
        while (($dot = strpos($domain, '.')) !== false) {
            $domain = substr($domain, $dot + 1);
            if ($wildcard = $this->index[RuleScope::Wildcard->value][$domain] ?? null) {
                yield $wildcard;
            }
        }
    }
}
