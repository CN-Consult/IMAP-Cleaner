<?php

use ImapCleaner\Commands\ContinuousCleaner\DomainRules;
use ImapCleaner\Commands\ContinuousCleaner\MailAddressLoader\DomainReader;
use ImapCleaner\Commands\ContinuousCleaner\MailInfo;
use ImapCleaner\Commands\ContinuousCleaner\MailParseException;
use ImapCleaner\Commands\ContinuousCleaner\MailParseHelper;
use PHPUnit\Framework\TestCase;

final class StabilityTest extends TestCase
{
    public function testSuffixBoundariesAndIdn(): void
    {
        self::assertSame(['*.example.co.uk', '*.shop.example.co.uk'], DomainRules::suggestions('A.Shop.Example.Co.UK'));
        self::assertSame([], DomainRules::suggestions('customer.github.io'));
        self::assertSame([], DomainRules::suggestions('example.co.uk'));
        self::assertSame('Name@xn--bcher-kva.de', DomainRules::address('Name@BÜCHER.DE'));
        self::assertFalse(DomainRules::wildcardAllowed('co.uk'));
        self::assertFalse(DomainRules::wildcardAllowed('foo.ck'));
        self::assertTrue(DomainRules::wildcardAllowed('www.ck'));
        $this->expectException(InvalidArgumentException::class);
        (new DomainReader())->addDomain('*.CO.UK');
    }

    public function testFoldedMixedCaseHeadersAndBadDate(): void
    {
        $headers = (new MailParseHelper())->parse_rfc822_headers("fRoM: Example\r\n <Name@Example.COM>\r\ndate: nonsense\r\n");
        $mail = new MailInfo((object) $headers);
        self::assertSame('Name@example.com', $mail->fromAddress());
        self::assertSame('', $mail->subject());
        self::assertSame(date('Y-m-d'), $mail->dateTime()->format('Y-m-d'));
        $this->expectException(MailParseException::class);
        (new MailParseHelper())->parse_rfc822_headers("From: one@example.com\r\nFROM: two@example.com\r\n");
    }
}
