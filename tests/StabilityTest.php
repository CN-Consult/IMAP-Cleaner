<?php

use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Mail\DomainRules;
use ImapCleaner\Mail\HeaderParser;
use ImapCleaner\Mail\MailParseException;
use PHPUnit\Framework\TestCase;

final class StabilityTest extends TestCase
{
    public function testPreviewPreservesSubjectWhenSenderIsUnusable(): void
    {
        foreach ([
            '' => 'missing',
            "From: invalid\r\n" => 'invalid',
            "From: one@example.org\r\nFrom: two@example.org\r\n" => 'ambiguous',
            "From: one@example.org, two@example.org\r\n" => 'ambiguous',
        ] as $from => $expected) {
            $header = $from."Subject: =?UTF-8?Q?Mailbox_full?=\r\n\r\n";
            $preview = ImapCleaner\Storage\DryReviews::preview(null, $header, ['body' => 'Warning']);
            self::assertSame($expected, $preview['sender_issue']);
            self::assertSame('Mailbox full', $preview['subject']);
        }
    }

    public function testSuffixBoundariesAndIdn(): void
    {
        self::assertSame(['*.example.co.uk', '*.shop.example.co.uk', '*.co.uk'], DomainRules::suggestions('A.Shop.Example.Co.UK'));
        self::assertSame(['*.github.io'], DomainRules::suggestions('customer.github.io'));
        self::assertSame(['*.co.uk'], DomainRules::suggestions('example.co.uk'));
        self::assertSame('Name@xn--bcher-kva.de', DomainRules::address('Name@BÜCHER.DE'));
        self::assertTrue(DomainRules::isPublicSuffix('co.uk'));
        self::assertTrue(DomainRules::isPublicSuffix('foo.ck'));
        self::assertFalse(DomainRules::isPublicSuffix('www.ck'));
        self::assertTrue(Rule::domain(Verdict::Spam, '*.CO.UK')->isBroad());
        self::assertFalse(Rule::domain(Verdict::Spam, '*.shop.co.uk')->isBroad());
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
