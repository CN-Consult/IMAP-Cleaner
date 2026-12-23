<?php

namespace ImapCleaner\Commands\ContinuousCleaner\MailAddressLoader;

use ImapCleaner\Commands\ContinuousCleaner\DomainRules;

class DomainReader extends ListReader
{
    private array $domains = [];

    public function canRead(string $_filename): bool
    {
        return str_ends_with($_filename, '.domains');
    }

    private function rule(string $value): string
    {
        $wildcard = str_starts_with($value, '*.');
        $base = DomainRules::normalize($wildcard ? substr($value, 2) : ltrim($value, '@'));
        if ($wildcard && !DomainRules::wildcardAllowed($base)) {
            throw new \InvalidArgumentException('Cannot block a public suffix');
        }
        return ($wildcard ? '*.' : '@').$base;
    }

    public function readAddressesFrom(string $_filename): array
    {
        foreach (array_keys(parent::readAddressesFrom($_filename)) as $rule) {
            if (!str_starts_with($rule, '@') && !str_starts_with($rule, '*')) {
                continue;
            }
            try {
                $this->domains[$this->rule($rule)] = true;
            } catch (\InvalidArgumentException) {
                error_log('Ignoring invalid or overly broad domain rule in '.basename($_filename));
            }
        }
        return [];
    }

    public function doesMailAddressMatch(string $_mailAddress): bool
    {
        $at = strrpos($_mailAddress, '@');
        if (!$at) {
            return false;
        }
        $domain = DomainRules::normalize(substr($_mailAddress, $at + 1));
        if (isset($this->domains['@'.$domain])) {
            return true;
        }
        while (($dot = strpos($domain, '.')) !== false) {
            $domain = substr($domain, $dot + 1);
            if (isset($this->domains['*.'.$domain])) {
                return true;
            }
        }
        return false;
    }

    public function addDomain(string $_domain): bool
    {
        $rule = $this->rule($_domain);
        if (!isset($this->domains[$rule])) {
            $this->append($rule);
            $this->domains[$rule] = true;
        }
        return true;
    }

    public function numberOfDomains(): int
    {
        return count($this->domains);
    }
}
