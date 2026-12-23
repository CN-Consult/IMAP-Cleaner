<?php

namespace ImapCleaner\Classification;

use ImapCleaner\Mail\MailAddress;

final class Classifier
{
    /** @var array<string, RuleMatcher> */
    private array $lists = [];

    /** @param iterable<Rule> $rules */
    public function __construct(iterable $rules)
    {
        foreach ([Verdict::Allow, Verdict::Gray, Verdict::Spam] as $verdict) {
            $this->lists[$verdict->value] = new RuleMatcher();
        }
        foreach ($rules as $rule) {
            $this->add($rule);
        }
    }

    public function add(Rule $rule): void
    {
        $this->lists[$rule->verdict->value]->add($rule);
    }

    public function match(MailAddress $address): ?Rule
    {
        // List priority takes precedence over specificity, as in the original CLI.
        foreach ($this->matches($address) as $rule) {
            return $rule;
        }
        return null;
    }

    /** @return iterable<Rule> All matches, winner first. */
    public function matches(MailAddress $address): iterable
    {
        foreach ($this->lists as $list) {
            yield from $list->matches($address);
        }
    }
}
