<?php

use ImapCleaner\Mail\SpamFlag;
use PHPUnit\Framework\TestCase;

final class SpamFlagTest extends TestCase
{
    public function testSpamFlagOnlyUsesRecognizedHeaderValues(): void
    {
        $yes = "X-Spam-Flag: YES\r\n";
        self::assertSame('YES', SpamFlag::inspect($yes."x-spam-flag:\r\n yes\r\n"));
        self::assertSame('NO', SpamFlag::inspect("X-SPAM-FLAG: no\n"));
        self::assertSame('ambiguous', SpamFlag::inspect($yes."X-Spam-Flag: NO\r\n"));
        self::assertSame('ambiguous', SpamFlag::inspect($yes."X-Spam-Flag: untrusted text\r\n"));
        self::assertSame('missing', SpamFlag::inspect("Subject: test\r\n X-Spam-Flag: YES\r\n\r\n".$yes));
        self::assertSame('unavailable', SpamFlag::inspect(null));
    }
}
