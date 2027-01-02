<?php

use ImapCleaner\Imap\ImapFailure;
use ImapCleaner\Imap\MailboxSession;
use PHPUnit\Framework\TestCase;

final class ImapFailureTest extends TestCase
{
    public function testSafeErrors(): void
    {
        foreach ([
            'getaddrinfo failed' => 'hostname lookup',
            'SSL negotiation failed: certificate verify failed' => 'certificate verification',
            'SSL operation failed' => 'TLS handshake',
            'Connection refused' => 'refused',
            'Connection timed out' => 'timed out',
            '[AUTHENTICATIONFAILED]' => 'authentication failed',
            'unknown response' => 'connection failed',
        ] as $detail => $expected) {
            $error = ImapFailure::diagnose($detail.' secret@test.example password123', 'connect');
            self::assertStringContainsString($expected, $error->getMessage());
            self::assertStringNotContainsString('password123', $error->getMessage());
            self::assertStringNotContainsString('secret@test.example', $error->getMessage());
        }
    }

    public function testDiagnosticsIncludeCauseWithoutCredentials(): void
    {
        try {
            MailboxSession::open('localhost', 993, 'cleaner@example.test', 'wrong-test-password', 'INBOX', true);
            self::fail('Expected login rejection');
        } catch (ImapFailure $e) {
            $log = \ImapCleaner\Worker\FailureLog::format('connecting', $e);
            self::assertStringContainsString('ImapCommandException', $log);
            self::assertStringContainsString('MailboxSession.php:', $log);
            self::assertStringNotContainsString('wrong-test-password', $log);
            self::assertStringNotContainsString('cleaner@example.test', $log);
        }
    }

    public function testWorkerLoginFailure(): void
    {
        $this->expectException(ImapFailure::class);
        $this->expectExceptionMessage('IMAP authentication failed');
        MailboxSession::open('localhost', 993, 'cleaner@example.test', 'wrong-test-password', 'INBOX', true);
    }
}
