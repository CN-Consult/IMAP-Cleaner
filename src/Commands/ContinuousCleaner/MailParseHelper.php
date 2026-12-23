<?php

namespace ImapCleaner\Commands\ContinuousCleaner;

class MailParseHelper
{
    public function parse_rfc822_headers(string $header_string): array
    {
        // Reference:
        // * Base: https://stackoverflow.com/questions/5631086/getting-x-mailer-attribute-in-php-imap/5631445#5631445
        // * Improved regex: https://stackoverflow.com/questions/5631086/getting-x-mailer-attribute-in-php-imap#comment61912182_5631445
        preg_match_all(
            '/([^:\s]+): (.*?(?:\r\n\s(?:.+?))*)\r\n/m',
            $header_string,
            $matches
        );
        return $this->array_combine_groupkeys($matches[1], $matches[2]);
    }

    private function array_combine_groupkeys(array $keys, array $values): array
    {
        // Reference: "welcome at el hyphen mustafa" on 2015-11-29 09:46 (http://php.net/manual/fr/function.array-combine.php#118397)
        $result = [];
        foreach ($keys as $i => $k) {
            $result[$k][] = $values[$i];
        }
        array_walk(
            $result,
            function (&$v) {
                $v = (count($v) === 1) ? array_pop($v) : $v;
            }
        );
        return $result;
    }
}
