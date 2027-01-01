<?php

namespace ImapCleaner\Classification;

use ImapCleaner\Mail\DomainRules;
use ImapCleaner\Mail\MailAddress;

final readonly class Rule
{
    private function __construct(public Verdict $verdict, public RuleScope $scope, public string $value, public ?Glob $glob = null)
    {
        if ($verdict === Verdict::Review) {
            throw new \InvalidArgumentException('Review is reserved for unmatched messages.');
        }
    }

    public static function sender(Verdict $verdict, MailAddress $address): self
    {
        return new self($verdict, RuleScope::Sender, $address->value);
    }

    public static function glob(Verdict $verdict, string $pattern): self
    {
        $glob = Glob::parse($pattern);
        return new self($verdict, $glob->local === null ? RuleScope::DomainGlob : RuleScope::AddressGlob, $glob->value(), $glob);
    }

    public static function pattern(Verdict $verdict, string $pattern): self
    {
        if (strpbrk($pattern, '*?') && !(str_starts_with($pattern, '*.') && !strpbrk(substr($pattern, 2), '*?@'))) {
            return self::glob($verdict, $pattern);
        }
        return str_contains($pattern, '@') ? self::sender($verdict, new MailAddress($pattern)) : self::domain($verdict, $pattern);
    }

    public function isBroad(): bool
    {
        return $this->glob?->broad() ?? ($this->scope === RuleScope::Wildcard && DomainRules::isPublicSuffix($this->value));
    }

    public static function domain(Verdict $verdict, string $pattern): self
    {
        $wildcard = str_starts_with($pattern, '*.');
        $domain = DomainRules::normalize($wildcard ? substr($pattern, 2) : ltrim($pattern, '@'));
        return new self($verdict, $wildcard ? RuleScope::Wildcard : RuleScope::Domain, $domain);
    }
}
