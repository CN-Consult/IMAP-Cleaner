<?php

namespace ImapCleaner\Classification;

use ImapCleaner\Mail\MailAddress;
use InvalidArgumentException;

/** Discover candidates from metadata only. Recount shortlisted patterns with the actual worker matcher. */
final class Campaigns
{
    private static function masks(string $host, ?string $local): array
    {
        $labels = explode('.', $host);
        if (count($labels) < 2) {
            return [];
        }
        $first = array_shift($labels);
        $suffix = implode('.', $labels);
        $result = [];
        if ($local !== null) {
            $result[] = $local.'@*.'.$suffix;
            if (preg_match('/[0-9]/', $local)) {
                $result[] = preg_replace('/[0-9]+/', '*', $local).'@'.$host;
            }
        }
        if (count($labels) > 1) {
            $result[] = '*.'.$suffix;
        }
        if (preg_match('/^([a-z0-9]{3,})-/', $first, $part)) {
            $result[] = $part[1].'-*.'.$suffix;
        }
        if (preg_match('/-([a-z0-9]{3,})$/', $first, $part)) {
            $result[] = '*-'.$part[1].'.'.$suffix;
        }
        if (preg_match('/[0-9]/', $first) && preg_match('/[a-z]/', $first)) {
            $result[] = preg_replace('/[0-9]+/', '*', $first).'.'.$suffix;
        }
        return $result;
    }

    /** Each input key is a distinct address or a domain with no observed local part. */
    public static function find(array $counts, int $limit = 20, int $minimum = 3): array
    {
        $frequency = $weight = [];
        foreach ($counts as $sender => $n) {
            $at = strrpos($sender, '@');
            $host = $at === false ? $sender : substr($sender, $at + 1);
            $local = $at === false ? null : substr($sender, 0, $at);
            if ($local !== null && strpbrk($local, '*?')) {
                continue;
            }
            foreach (self::masks($host, $local) as $mask) {
                $frequency[$mask] = ($frequency[$mask] ?? 0) + 1;
                $weight[$mask] = ($weight[$mask] ?? 0) + $n;
            }
        }
        arsort($weight);
        $matcher = new RuleMatcher();
        $patterns = [];
        foreach ($weight as $mask => $_) {
            if ($frequency[$mask] < $minimum) {
                continue;
            }
            try {
                $rule = Rule::pattern(Verdict::Spam, $mask);
            } catch (InvalidArgumentException) {
                continue;
            }
            if ($rule->isBroad()) {
                continue;
            }
            $matcher->add($rule);
            $patterns[$rule->value] = ['pattern' => $mask, 'scope' => $rule->scope->value,
                'messages' => 0, 'distinct_senders' => 0, 'domains' => [], 'examples' => []];
            if (count($patterns) >= $limit * 3) {
                break;
            }
        }
        if (!$patterns) {
            return [];
        }
        foreach ($counts as $sender => $n) {
            $domainOnly = !str_contains($sender, '@');
            $address = new MailAddress($domainOnly ? 'sample@'.$sender : $sender);
            foreach ($matcher->matches($address) as $rule) {
                if ($domainOnly && $rule->scope === RuleScope::AddressGlob) {
                    continue;
                }
                $item = &$patterns[$rule->value];
                $item['messages'] += $n;
                $item['distinct_senders'] += (int) !$domainOnly;
                if (count($item['examples']) < 5 && (!isset($item['domains'][$address->domain]) || $rule->glob?->local !== null)) {
                    $item['examples'][] = $sender;
                }
                $item['domains'][$address->domain] = true;
                unset($item);
            }
        }
        $result = [];
        foreach ($patterns as $item) {
            $item['distinct_domains'] = count($item['domains']);
            unset($item['domains']);
            if ($item['distinct_domains'] >= $minimum || ($item['scope'] === 'address_glob'
                && !strpbrk(explode('@', $item['pattern'])[1], '*?') && $item['distinct_senders'] >= $minimum)) {
                $result[] = $item;
            }
        }
        usort($result, static fn ($a, $b) => $b['messages'] <=> $a['messages'] ?: strcmp($a['pattern'], $b['pattern']));
        return array_slice($result, 0, $limit);
    }
}
