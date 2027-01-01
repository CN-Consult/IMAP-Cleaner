<?php

namespace ImapCleaner\Mail;

final class HeaderParser
{
    public function parse(string $raw): Message
    {
        $headers = [];
        $multiple = false;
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
                $multiple = true;
            }
            $headers[$key] ??= trim($value);
        }
        $subject = self::decode($headers['Subject'] ?? '');
        if ($multiple) {
            throw new MailParseException('ambiguous', $subject);
        }
        $from = $headers['From'] ?? '';
        if ($from === '' || str_contains($from, "\0")) {
            throw new MailParseException($from === '' ? 'missing' : 'invalid', $subject);
        }
        $parsed = mailparse_rfc822_parse_addresses($from);
        if (!is_array($parsed) || count($parsed) !== 1 || empty($parsed[0]['address'])) {
            throw new MailParseException(is_array($parsed) && count($parsed) > 1 ? 'ambiguous' : 'invalid', $subject);
        }
        try {
            $address = new MailAddress($parsed[0]['address']);
        } catch (\InvalidArgumentException) {
            throw new MailParseException('invalid', $subject);
        }
        if (!filter_var($address->value, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE)) {
            throw new MailParseException('invalid', $subject);
        }
        $name = self::decode($parsed[0]['display'] ?? '');
        return new Message(
            $address,
            $name === $address->value ? '' : $name,
            $subject,
            $this->date($headers['Date'] ?? '')
        );
    }

    private function date(string $date): \DateTimeImmutable
    {
        if ($date !== '' && !str_contains($date, "\0")) {
            foreach ([DATE_RFC2822, 'd M Y H:i:s O', DATE_RFC2822.'*', 'd M Y H:i:s O*'] as $format) {
                $parsed = \DateTimeImmutable::createFromFormat($format, $date);
                if ($parsed && !\DateTimeImmutable::getLastErrors()) {
                    return $parsed;
                }
            }
        }
        return new \DateTimeImmutable();
    }

    private static function decode(string $value): string
    {
        $parts = imap_mime_header_decode(str_replace("\0", '', $value));
        $text = $parts ? implode('', array_column($parts, 'text')) : $value;
        return preg_replace('/[\x00-\x1f\x7f]/', ' ', $text);
    }
}
