<?php

namespace ImapCleaner\Mail;

use Pdp\Rules;

final class DomainRules
{
    public static function normalize(string $domain): string
    {
        $domain = rtrim($domain, '.');
        if ($domain === '' || !mb_check_encoding($domain, 'UTF-8')) {
            throw new \InvalidArgumentException('Empty or invalid domain');
        }
        $ascii = idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_USE_STD3_RULES);
        if (!$ascii || !filter_var($ascii, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new \InvalidArgumentException('Invalid domain');
        }
        return strtolower($ascii);
    }

    public static function address(string $address): string
    {
        $at = strrpos($address, '@');
        if (!$at || preg_match('/[\x00-\x1f\x7f]/', $address)) {
            throw new \InvalidArgumentException('Invalid address');
        }
        return substr($address, 0, $at + 1).self::normalize(substr($address, $at + 1));
    }

    public static function isPublicSuffix(string $base): bool
    {
        static $rules;
        $rules ??= Rules::fromPath(__DIR__.'/../../resources/public_suffix_list.dat');
        return !str_contains($base, '.') || $rules->resolve($base)->registrableDomain()->toString() === '';
    }

    public static function suggestions(string $domain): array
    {
        $labels = explode('.', self::normalize($domain));
        $choices = $broad = [];
        while (count($labels) > 2) {
            array_shift($labels);
            $base = implode('.', $labels);
            if (self::isPublicSuffix($base)) {
                $broad[] = '*.'.$base;
            } else {
                $choices[] = '*.'.$base;
            }
        }
        return [...array_reverse($choices), ...$broad];
    }
}
