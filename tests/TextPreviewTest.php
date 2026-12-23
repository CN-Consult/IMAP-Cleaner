<?php

use ImapCleaner\Mail\TextPreview;
use PHPUnit\Framework\TestCase;

final class TextPreviewTest extends TestCase
{
    public function testHtmlIsReducedToText(): void
    {
        $body = '<head><style>.tracking{}</style></head><script>alert(1)</script>'
            .'<img src="https://tracking.invalid/pixel"><p>One &amp; two</p>';
        self::assertSame('One & two', TextPreview::extract('Content-Type: text/html', $body));
    }

    public function testPlainTextPreferredAndAttachmentsSkipped(): void
    {
        $body = "--xyz\r\nContent-Type: text/plain\r\nContent-Disposition: attachment\r\n\r\nSecret\r\n"
            ."--xyz\r\nContent-Type: text/html\r\n\r\n<b>HTML</b>\r\n"
            ."--xyz\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            .base64_encode("Hallo\nWelt")."\r\n--xyz--\r\n";
        self::assertSame('Hallo Welt', TextPreview::extract('Content-Type: multipart/mixed; boundary=xyz', $body));
    }

    public function testPreviewIsBoundedAndDecodesQuotedPrintable(): void
    {
        $header = "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable";
        self::assertSame(str_repeat('ü', 480), TextPreview::extract($header, str_repeat('=C3=BC', 900)));
        self::assertSame('', TextPreview::extract('Content-Type: application/octet-stream', 'binary'));
    }
}
