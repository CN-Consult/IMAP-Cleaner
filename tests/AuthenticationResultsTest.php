<?php

use ImapCleaner\Mail\AuthenticationResults;
use PHPUnit\Framework\TestCase;

final class AuthenticationResultsTest extends TestCase
{
    public function testOnlyExplicitAccountAndTrustedHeaderCanSupplyResults(): void
    {
        $previous = getenv('IMAP_CLEANER_TRUSTED_AUTHSERV_IDS');
        putenv('IMAP_CLEANER_TRUSTED_AUTHSERV_IDS={"1":"MX.test"}');
        try {
            $auth = AuthenticationResults::forAccount(1);
            $fake = "Authentication-Results: mx.test.attacker.test; dmarc=pass\r\n";
            $real = "AUTHENTICATION-RESULTS: mx.test;\r\n\tspf=fail (bad (sender); dmarc=pass);\r\n"
                ." dkim=pass header.d=example.test; dkim=fail reason=\"oops; dmarc=pass\"; DMARC=fail\r\n";
            self::assertSame(['status' => 'trusted', 'authserv_id' => 'mx.test', 'spf' => ['fail'],
                'dkim' => ['pass','fail'], 'dmarc' => ['fail']], $auth->inspect($fake.$real));
            self::assertSame(['status' => 'untrusted'], $auth->inspect($fake));
            self::assertSame(['status' => 'missing'], $auth->inspect("Subject: test\r\n\r\n".$real));
            self::assertSame(['status' => 'unavailable'], $auth->inspect(null));
            self::assertSame(['status' => 'ambiguous'], $auth->inspect($real.$real));
            $dkim = "Authentication-Results: mx.test;\r\n dkim=pass header.d=sender.test header.b=\"abcd\"\r\n";
            $spf = "Authentication-Results: mx.test;\r\n spf=pass smtp.mailfrom=user@forwarder.test\r\n";
            self::assertSame(
                ['status' => 'trusted', 'authserv_id' => 'mx.test', 'dkim' => ['pass'], 'spf' => ['pass']],
                $auth->inspect($dkim.$spf.$fake)
            );
            self::assertSame(['status' => 'ambiguous'], $auth->inspect($dkim.$spf."Authentication-Results: mx.test; spf=fail\r\n"));
            self::assertSame(['status' => 'invalid'], $auth->inspect($real." (unterminated"));
            self::assertSame(['status' => 'not_configured'], AuthenticationResults::forAccount(2)->inspect($real));
        } finally {
            putenv('IMAP_CLEANER_TRUSTED_AUTHSERV_IDS'.($previous === false ? '' : '='.$previous));
        }
    }
}
