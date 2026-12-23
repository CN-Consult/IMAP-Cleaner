<?php

namespace ImapCleaner\Classification;

use ImapCleaner\Mail\MailAddress;

/** Indexed by scope so matching cost depends on domain depth, not list size. */
final class RuleMatcher
{
    private array $index = [];

    public function add(Rule $rule): void
    {
        $this->index[$rule->scope->value][$rule->value] = $rule;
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
        while (($dot = strpos($domain, '.')) !== false) {
            $domain = substr($domain, $dot + 1);
            if ($wildcard = $this->index[RuleScope::Wildcard->value][$domain] ?? null) {
                yield $wildcard;
            }
        }
    }
}
