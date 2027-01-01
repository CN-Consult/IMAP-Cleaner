<?php

namespace ImapCleaner\Mail;

/** An unverified mail header, independent of the receiving server's authentication results. */
final class SpamFlag
{
    public static function inspect(?string $header): string
    {
        if ($header === null || strlen($header) > 262144) {
            return 'unavailable';
        }
        $head = preg_split('/\r?\n\r?\n/', $header, 2)[0];
        $head = preg_replace('/\r?\n[ \t]+/', ' ', $head);
        if (!preg_match_all('/^X-Spam-Flag:([^\r\n]*)/mi', $head, $fields)) {
            return 'missing';
        }
        $result = null;
        foreach ($fields[1] as $field) {
            $value = strtoupper(trim($field, " \t"));
            if (!in_array($value, ['YES', 'NO'], true) || ($result !== null && $value !== $result)) {
                return 'ambiguous';
            }
            $result = $value;
        }
        return $result;
    }
}
