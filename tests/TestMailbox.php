<?php

final class TestMailbox
{
    private const SERVER = '{localhost:993/imap/ssl}';
    public const USER = 'cleaner@example.test';

    public static function connect(string $folder = 'INBOX'): IMAP\Connection
    {
        if (getenv('IMAP_CLEANER_FIXTURE') !== '1' || getcwd() !== '/app') {
            throw new LogicException('Run the mailbox fixtures inside the isolated dev container.');
        }
        return imap_open(self::SERVER.$folder, self::USER, 'test-only', 0, 1);
    }

    public static function reset(): void
    {
        $imap = self::connect();
        foreach (glob('data/statsDB/'.self::USER.'/*.json') as $stats) {
            unlink($stats);
        }
        $existing = imap_list($imap, self::SERVER, '*');
        foreach (['INBOX', 'Spam', 'Graylist', 'Review'] as $folder) {
            $name = self::SERVER.$folder;
            if (!in_array($name, $existing, true) && !imap_createmailbox($imap, $name)) {
                throw new RuntimeException("Cannot create $folder");
            }
            if (!imap_reopen($imap, $name)) {
                throw new RuntimeException("Cannot open $folder");
            }
            if (imap_num_msg($imap) && (!imap_delete($imap, '1:*') || !imap_expunge($imap))) {
                throw new RuntimeException("Cannot reset $folder");
            }
        }
        imap_close($imap);
        foreach (['white', 'gray', 'black'] as $list) {
            foreach (['list', 'domains'] as $type) {
                file_put_contents("config/{$list}list/dynamic.$type", '');
            }
        }
    }

    public static function deliver(string $from, string $subject, string $age = 'now'): void
    {
        $imap = self::connect();
        $time = new DateTimeImmutable($age);
        $message = "From: Tester <$from>\r\nTo: ".self::USER."\r\nSubject: $subject\r\n"
            ."Date: ".$time->format(DATE_RFC2822)."\r\n\r\nSynthetic test message.\r\n";
        if (!imap_append($imap, self::SERVER.'INBOX', $message, '', $time->format('d-M-Y H:i:s O'))) {
            throw new RuntimeException("Cannot deliver $subject");
        }
        imap_close($imap);
    }

    public static function subjects(string $folder): array
    {
        $imap = self::connect($folder);
        $subjects = imap_num_msg($imap) ? array_column(imap_fetch_overview($imap, '1:*'), 'subject') : [];
        imap_close($imap);
        return $subjects;
    }

    public static function seed(): void
    {
        self::reset();
        file_put_contents('config/whitelist/dynamic.list', "friend@example.test\n");
        file_put_contents('config/graylist/dynamic.domains', "@news.example.test\n");
        file_put_contents('config/blacklist/dynamic.domains', "*.ads.example.test\n");
        self::deliver('friend@example.test', 'Welcome');
        self::deliver('daily@news.example.test', 'Newsletter');
        self::deliver('offer@sub.ads.example.test', 'Offer');
        self::deliver('new@unknown.example.test', 'Unknown');
    }
}
