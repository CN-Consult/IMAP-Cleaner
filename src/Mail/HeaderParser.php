<?php

namespace ImapCleaner\Mail;

final class HeaderParser
{
    public function parse(string $raw): Message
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
        $from = $headers['From'] ?? '';
        if (!is_string($from) || $from === '' || str_contains($from, "\0")) {
            throw new MailParseException('Missing or invalid From header');
        }
        $parsed = mailparse_rfc822_parse_addresses($from);
        if (!is_array($parsed) || count($parsed) !== 1 || empty($parsed[0]['address'])) {
            throw new MailParseException('Expected one sender');
        }
        try {
            $address = new MailAddress($parsed[0]['address']);
        } catch (\InvalidArgumentException) {
            throw new MailParseException('Invalid sender');
        }
        if (!filter_var($address->value, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE)) {
            throw new MailParseException('Invalid sender');
        }
        $name = self::decode($parsed[0]['display'] ?? '');
        return new Message(
            $address,
            $name === $address->value ? '' : $name,
            self::decode($headers['Subject'] ?? ''),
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
