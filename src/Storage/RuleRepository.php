<?php

namespace ImapCleaner\Storage;

use ImapCleaner\Classification\Rule;

interface RuleRepository
{
    /** @return iterable<Rule> */
    public function all(): iterable;

    public function save(Rule $rule, string $displayName): void;
}
