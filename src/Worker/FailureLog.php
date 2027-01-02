<?php

namespace ImapCleaner\Worker;

use DirectoryTree\ImapEngine\Exceptions\ImapCommandException;
use ImapCleaner\Imap\ImapFailure;
use Throwable;

/** Log locations and call paths without arguments, server literals or credentials. */
final class FailureLog
{
    public static function format(string $operation, Throwable $error): string
    {
        $lines = [$operation];
        do {
            $detail = $error->getMessage();
            if ($error instanceof ImapFailure) {
                $detail .= ' '.$error->context;
            } elseif ($error instanceof ImapCommandException) {
                $response = (string) $error->response();
                preg_match('/^\S+\s+(NO|BAD)(?:\s+\[([A-Z-]+)\])?/i', $response, $parts);
                $detail = 'Command rejected '.($parts[1] ?? '').' '.($parts[2] ?? '');
            } elseif ($error instanceof \DirectoryTree\ImapEngine\Exceptions\Exception || $error instanceof \ErrorException) {
                $detail = 'Raw protocol or warning text omitted';
            }
            $detail = preg_replace('/[\x00-\x1f\x7f]/', ' ', $detail);
            $detail = preg_replace('/\b(password|passphrase|authorization|token|secret|login|authenticate)\b.*/i', '$1 [redacted]', $detail);
            $lines[] = sprintf('%s (code %s) %s at %s:%d', $error::class, $error->getCode(), substr($detail, 0, 1000), $error->getFile(), $error->getLine());
            foreach ($error->getTrace() as $frame) {
                $lines[] = sprintf(
                    '  %s:%d %s%s%s()',
                    $frame['file'] ?? '[internal]',
                    $frame['line'] ?? 0,
                    $frame['class'] ?? '',
                    $frame['type'] ?? '',
                    $frame['function']
                );
            }
        } while ($error = $error->getPrevious());
        return implode("\n", $lines);
    }
}
