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
        $domain = $address->domain;
        $exact = $this->index[RuleScope::Sender->value][$address->value]
            ?? $this->index[RuleScope::Domain->value][$domain] ?? null;
        if ($exact) {
            return $exact;
        }
        while (($dot = strpos($domain, '.')) !== false) {
            $domain = substr($domain, $dot + 1);
            $wildcard = $this->index[RuleScope::Wildcard->value][$domain] ?? null;
            if ($wildcard) {
                return $wildcard;
            }
        }
        return null;
    }
}
