<?php

namespace ImapCleaner\Classification;

use ImapCleaner\Mail\DomainRules;
use ImapCleaner\Mail\MailAddress;
use InvalidArgumentException;

/** Bounded, whole-component matching. Domain stars never consume a dot. */
final readonly class Glob
{
    private function __construct(public ?string $local, public array $labels)
    {
    }

    public static function parse(string $value): self
    {
        if (strlen($value) > 318 || !strpbrk($value, '*?') || str_contains($value, '**')) {
            throw new InvalidArgumentException('Use * or ? in the pattern. Consecutive stars are not supported.');
        }
        $local = null;
        if (str_contains($value, '@')) {
            [$local, $value] = explode('@', $value, 2);
            if (!preg_match('/^[a-zA-Z0-9._+%?*=-]{1,64}$/D', $local) || !preg_match('/[a-zA-Z0-9]/', $local)) {
                throw new InvalidArgumentException('An address glob needs a local part with at least one letter or digit.');
            }
        }
        $labels = explode('.', strtolower($value));
        if (count($labels) < 2 || strlen($value) > 253 || strpbrk(end($labels), '*?')) {
            throw new InvalidArgumentException('Use a fixed final domain label such as .com.');
        }
        foreach ($labels as $label) {
            if (!preg_match('/^(?!-)[a-z0-9*?-]{1,63}(?<!-)$/D', $label)) {
                throw new InvalidArgumentException('Use valid ASCII domain labels or punycode, with * and ? as placeholders.');
            }
        }
        if ($local === null && $labels[0] === '*' && !strpbrk(implode('.', array_slice($labels, 1)), '*?')) {
            throw new InvalidArgumentException('Use the Wildcard type for *.domain.');
        }
        return new self($local, $labels);
    }

    public function value(): string
    {
        return ($this->local === null ? '' : $this->local.'@').implode('.', $this->labels);
    }

    public function broad(): bool
    {
        if ($this->local !== null) {
            return false;
        }
        $fixed = [];
        foreach (array_reverse($this->labels) as $label) {
            if (strpbrk($label, '*?')) {
                return !preg_match('/[a-z0-9]/', $label) && DomainRules::isPublicSuffix(implode('.', $fixed));
            }
            array_unshift($fixed, $label);
        }
        return false;
    }

    public function matches(string $local, array $labels): bool
    {
        if (count($labels) !== count($this->labels) || ($this->local !== null && !self::accepts($this->local, $local))) {
            return false;
        }
        foreach ($this->labels as $i => $label) {
            if (!self::accepts($label, $labels[$i])) {
                return false;
            }
        }
        return true;
    }

    private static function accepts(string $mask, string $text): bool
    {
        if ($mask === '*') {
            return true;
        }
        if (!strpbrk($mask, '*?')) {
            return $mask === $text;
        }
        $chars = mb_str_split($text);
        $i = $j = $retry = 0;
        $star = -1;
        while (isset($chars[$j])) {
            $token = $mask[$i] ?? '';
            if ($token === '*') {
                $star = $i++;
                $retry = $j;
            } elseif ($token === '?' || $token === $chars[$j]) {
                ++$i;
                ++$j;
            } elseif ($star >= 0) {
                $i = $star + 1;
                $j = ++$retry;
            } else {
                return false;
            }
        }
        return trim(substr($mask, $i), '*') === '';
    }

    /** Test for a common string by walking pairs of positions in two masks. */
    private static function intersects(string $a, string $b): bool
    {
        if (!strpbrk($a, '*?')) {
            return self::accepts($b, $a);
        }
        if (!strpbrk($b, '*?')) {
            return self::accepts($a, $b);
        }
        $pending = [[0, 0]];
        $visited = [];
        while ($pending) {
            [$i, $j] = array_pop($pending);
            if (isset($visited[$i][$j])) {
                continue;
            }
            $visited[$i][$j] = true;
            $x = $a[$i] ?? '';
            $y = $b[$j] ?? '';
            if ($x === '' && $y === '') {
                return true;
            }
            if ($x === '*') {
                $pending[] = [$i + 1, $j];
            }
            if ($y === '*') {
                $pending[] = [$i, $j + 1];
            }
            if ($x !== '' && $y !== '' && ($x === $y || strpbrk($x.$y, '*?'))) {
                $pending[] = [$i + (int) ($x !== '*'), $j + (int) ($y !== '*')];
            }
        }
        return false;
    }

    public function overlaps(Rule $other): bool
    {
        if ($other->glob) {
            $labels = $other->glob->labels;
            if ($this->local !== null && $other->glob->local !== null && !self::intersects($this->local, $other->glob->local)) {
                return false;
            }
        } elseif ($other->scope === RuleScope::Sender) {
            $sender = new MailAddress($other->value);
            return $this->matches($sender->local, explode('.', $sender->domain));
        } else {
            $labels = explode('.', $other->value);
            if ($other->scope === RuleScope::Wildcard) {
                if (count($this->labels) <= count($labels)) {
                    return false;
                }
                $labels = array_pad($labels, -count($this->labels), '*');
            }
        }
        if (count($this->labels) !== count($labels)) {
            return false;
        }
        foreach ($labels as $i => $label) {
            if (!self::intersects($this->labels[$i], $label)) {
                return false;
            }
        }
        return true;
    }
}
