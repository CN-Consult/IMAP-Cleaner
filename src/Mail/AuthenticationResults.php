<?php

namespace ImapCleaner\Mail;

/** Report only the configured receiving server's results. Never infer trust from From or Received. */
final readonly class AuthenticationResults
{
    private function __construct(public ?string $trusted)
    {
    }

    public static function forAccount(int $account): self
    {
        $map = json_decode(getenv('IMAP_CLEANER_TRUSTED_AUTHSERV_IDS') ?: '{}');
        $id = $map instanceof \stdClass ? ($map->{$account} ?? null) : null;
        return new self(is_string($id) && preg_match('/^[a-z0-9][a-z0-9.-]{0,252}$/iD', $id) ? strtolower($id) : null);
    }

    public function inspect(?string $header): array
    {
        if (!$this->trusted) {
            return ['status' => 'not_configured'];
        }
        if ($header === null || strlen($header) > 262144) {
            return ['status' => 'unavailable'];
        }
        $head = preg_split('/\r?\n\r?\n/', $header, 2)[0];
        $head = preg_replace('/\r?\n[ \t]+/', ' ', $head);
        if (!preg_match_all('/^Authentication-Results:([^\r\n]*)/mi', $head, $fields)) {
            return ['status' => 'missing'];
        }
        $results = null;
        foreach ($fields[1] as $field) {
            $parts = explode(';', strtolower(trim($field)), 2);
            if (!preg_match('/^'.preg_quote($this->trusted, '/').'(?:[ \t]+1)?[ \t]*$/D', $parts[0])) {
                continue;
            }
            if (!isset($parts[1]) || strlen($field) > 8192) {
                return ['status' => 'ambiguous'];
            }
            $methods = self::methods($parts[1]);
            if ($methods === null) {
                return ['status' => 'invalid'];
            }
            // AXIGEN reports each method separately. Never let a second field override a result.
            if ($results !== null && (!$results || !$methods || array_intersect_key($results, $methods))) {
                return ['status' => 'ambiguous'];
            }
            $results = ($results ?? []) + $methods;
        }
        if ($results === null) {
            return ['status' => 'untrusted'];
        }
        return ['status' => $results ? 'trusted' : 'missing', 'authserv_id' => $this->trusted] + $results;
    }

    /** Ignore comments and quoted values, including embedded semicolons. Fail closed on unsupported syntax. */
    private static function methods(string $input): ?array
    {
        $plain = '';
        $depth = 0;
        $quoted = false;
        for ($i = 0; $i < strlen($input); ++$i) {
            $char = $input[$i];
            if (($quoted || $depth) && $char === '\\') {
                ++$i;
            } elseif (!$depth && $char === '"') {
                $quoted = !$quoted;
                $plain .= ' ';
            } elseif (!$quoted && $char === '(') {
                ++$depth;
                $plain .= ' ';
            } elseif (!$quoted && $char === ')') {
                if (--$depth < 0) {
                    return null;
                }
            } elseif (!$quoted && !$depth) {
                $plain .= $char;
            }
        }
        if ($depth || $quoted) {
            return null;
        }
        $results = [];
        foreach (explode(';', $plain) as $part) {
            if (!preg_match('/^\s*(spf|dkim|dmarc)(?:\/[0-9]+)?\s*=\s*(pass|fail|none|neutral|softfail|temperror|permerror|policy)(?:\s|$)/D', $part, $match)) {
                continue;
            }
            $results[$match[1]][] = $match[2];
        }
        return $results;
    }
}
