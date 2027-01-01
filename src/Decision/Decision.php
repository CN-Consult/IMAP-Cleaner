<?php

namespace ImapCleaner\Decision;

use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Mail\DomainRules;
use ImapCleaner\Mail\MailAddress;

final readonly class Decision
{
    private function __construct(public Verdict $verdict, public ?Rule $newRule = null)
    {
    }

    public static function once(Verdict $verdict): self
    {
        return new self($verdict);
    }

    public static function single(string $choice): ?Verdict
    {
        return match ($choice) {
            'allow:once' => Verdict::Allow,
            'gray:once' => Verdict::Gray,
            'spam:once' => Verdict::Spam,
            default => null,
        };
    }

    /** @return array<string, self> Stable IDs in the original CLI order. */
    public static function options(MailAddress $sender): array
    {
        $options = $broad = [];
        foreach (DomainRules::suggestions($sender->domain) as $pattern) {
            $rule = Rule::domain(Verdict::Spam, $pattern);
            if ($rule->isBroad()) {
                $broad['black:'.$pattern] = new self(Verdict::Spam, $rule);
            } else {
                $options['black:'.$pattern] = new self(Verdict::Spam, $rule);
            }
        }
        foreach ([Verdict::Spam, Verdict::Gray, Verdict::Allow] as $verdict) {
            $options[$verdict->value.':domain'] = new self($verdict, Rule::domain($verdict, $sender->domain));
            $options[$verdict->value.':sender'] = new self($verdict, Rule::sender($verdict, $sender));
        }
        $options['spam:once'] = self::once(Verdict::Spam);
        return $options + $broad;
    }
}
