<?php

namespace ImapCleaner\Imap;

use RuntimeException;

/** Only fixed messages may reach the UI. Server replies can contain credentials. */
final class ImapFailure extends RuntimeException
{
    private function __construct(string $reason, public readonly bool $connection, ?\Throwable $cause = null, public readonly string $context = '')
    {
        parent::__construct($reason, 0, $cause);
    }

    public static function operation(string $reason, ?\Throwable $cause = null, string $context = ''): self
    {
        return new self($reason, $cause instanceof \DirectoryTree\ImapEngine\Exceptions\ImapConnectionException, $cause, $context);
    }

    public static function diagnose(#[\SensitiveParameter] string $detail, string $stage, bool $connection = false, ?\Throwable $cause = null): self
    {
        $reason = match (true) {
            (bool) preg_match('/getaddrinfo|name or service not known|name resolution|unknown host|no such host|host not found|php_network_getaddresses/i', $detail)
                => 'IMAP hostname lookup failed. Check the hostname and DNS',
            (bool) preg_match('/certificate|self.signed|unknown ca|did not match expected/i', $detail)
                => 'IMAP certificate verification failed. Check the hostname, certificate chain and expiry',
            (bool) preg_match('/timed? out|timeout/i', $detail)
                => 'IMAP request timed out. Check server availability and network access',
            (bool) preg_match('/connection refused/i', $detail)
                => 'IMAP connection refused. Check the port and IMAP service',
            (bool) preg_match('/network is unreachable|no route to host|cannot assign requested address/i', $detail)
                => 'IMAP server unreachable. Check network access and IP configuration',
            (bool) preg_match('/authenticat(ionfailed|ion failed|e to imap)|invalid credentials|login (failed|denied)|invalid password|bad password/i', $detail)
                => 'IMAP authentication failed. Check the login email and password or app password',
            (bool) preg_match('/ssl (negotiation|operation|error)|tls (handshake|negotiation)|enable crypto|establish tls|wrong version number/i', $detail)
                => 'IMAP TLS handshake failed. Check the TLS port and server settings',
            $connection => 'IMAP connection failed. Check the server, TLS port and network access',
            $stage === 'login' => 'IMAP login failed. Check credentials and supported authentication methods',
            $stage === 'preview' => 'IMAP could not read this message. Try opening the preview again',
            $stage === 'folders' => 'IMAP folder listing failed. Check mailbox permissions',
            $stage === 'select' => 'IMAP folder could not be opened. Check the selected folder and permissions',
            $stage === 'capability' => 'IMAP server capabilities could not be read',
            default => 'IMAP connection failed. Check the server, TLS port and login',
        };
        return new self($reason, $connection, $cause, $stage);
    }
}
