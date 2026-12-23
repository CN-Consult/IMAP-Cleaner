<?php

namespace ImapCleaner\Commands\ContinuousCleaner;

class MailParseHelper
{
    public function parse_rfc822_headers(string $raw): array
    {
        $headers = [];
        $raw = preg_replace('/\r?\n[ \t]+/', ' ', $raw);
        foreach (preg_split('/\r?\n/', $raw) as $line) {
            if ($line === '') {
                break;
            }
            if (!str_contains($line, ':')) {
                continue;
            }
            [$key, $value] = explode(':', $line, 2);
            $key = ucfirst(strtolower(trim($key)));
            if ($key === 'From' && isset($headers[$key])) {
                throw new MailParseException('Ambiguous From headers');
            }
            $headers[$key] ??= trim($value);
        }
        return $headers;
    }
}
