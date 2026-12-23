<?php

use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Mail\DomainRules;
use ImapCleaner\Mail\HeaderParser;
use ImapCleaner\Mail\MailParseException;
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
        Rule::domain(Verdict::Spam, '*.CO.UK');
    }

    public function testQuarantineKeepsOriginalDateWithoutTrailingComment(): void
    {
        $mail = (new HeaderParser())->parse("From: one@example.org\r\nDate: Wed, 23 Dec 2020 10:11:12 +0000\r\n");
        self::assertSame('2020-12-23T10:11:12+00:00', $mail->date->format(DATE_ATOM));
    }

    public function testFoldedMixedCaseHeadersAndBadDate(): void
    {
        $mail = (new HeaderParser())->parse("fRoM: Example\r\n <Name@Example.COM>\r\ndate: nonsense\r\n");
        self::assertSame('Name@example.com', $mail->sender->value);
        self::assertSame('', $mail->subject);
        self::assertSame(date('Y-m-d'), $mail->date->format('Y-m-d'));
        $this->expectException(MailParseException::class);
        (new HeaderParser())->parse("From: one@example.com\r\nFROM: two@example.com\r\n");
    }
}
