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
        foreach ($this->lists as $list) {
            if ($rule = $list->match($address)) {
                return $rule;
            }
        }
        return null;
    }
}
