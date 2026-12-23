<?php

namespace ImapCleaner\Classification;

use ImapCleaner\Mail\DomainRules;
use ImapCleaner\Mail\MailAddress;

final readonly class Rule
{
    private function __construct(public Verdict $verdict, public RuleScope $scope, public string $value)
    {
        if ($verdict === Verdict::Review) {
            throw new \InvalidArgumentException('Review is reserved for unmatched messages.');
        }
    }

    public static function sender(Verdict $verdict, MailAddress $address): self
    {
        return new self($verdict, RuleScope::Sender, $address->value);
    }

    public static function domain(Verdict $verdict, string $pattern): self
    {
        $wildcard = str_starts_with($pattern, '*.');
        $domain = DomainRules::normalize($wildcard ? substr($pattern, 2) : ltrim($pattern, '@'));
        if ($wildcard && !DomainRules::wildcardAllowed($domain)) {
            throw new \InvalidArgumentException('Cannot match a public suffix');
        }
        return new self($verdict, $wildcard ? RuleScope::Wildcard : RuleScope::Domain, $domain);
    }
}
