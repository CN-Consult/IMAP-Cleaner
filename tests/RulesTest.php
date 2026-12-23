<?php

use ImapCleaner\Classification\Classifier;
use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Mail\MailAddress;
use ImapCleaner\Storage\FileRuleRepository;
use ImapCleaner\Storage\VcfReader;
use PHPUnit\Framework\TestCase;

final class RulesTest extends TestCase
{
    public function testRulesSurviveReload(): void
    {
        $dir = sys_get_temp_dir().'/rules-'.bin2hex(random_bytes(6));
        mkdir($dir);
        mkdir($dir.'/empty');
        try {
            $rules = new FileRuleRepository($dir.'/empty', $dir.'/empty', $dir);
            $rules->save(Rule::sender(Verdict::Spam, new MailAddress('a@example.test')), 'Test');
            $rules->save(Rule::domain(Verdict::Spam, 'news.example.test'), '');
            $rules->save(Rule::domain(Verdict::Spam, '*.ads.example.test'), '');
            $loaded = new Classifier($rules->all());
            foreach (['a@example.test', 'a@news.example.test', 'a@b.c.ads.example.test', 'a@B.C.ADS.EXAMPLE.TEST', 'a@NEWS.EXAMPLE.TEST', 'a@EXAMPLE.TEST'] as $address) {
                self::assertSame(Verdict::Spam, $loaded->match(new MailAddress($address))?->verdict, $address);
            }
            foreach (['b@example.test', 'a@b.news.example.test', 'a@ads.example.test', 'a@badads.example.test'] as $address) {
                self::assertNull($loaded->match(new MailAddress($address)), $address);
            }
        } finally {
            unlink($dir.'/dynamic.list');
            unlink($dir.'/dynamic.domains');
            rmdir($dir.'/empty');
            rmdir($dir);
        }
    }

    public function testExistingFilesAreReadWithoutModifyingThem(): void
    {
        $dir = sys_get_temp_dir().'/lists-'.bin2hex(random_bytes(6));
        mkdir($dir);
        foreach (['white', 'gray', 'black'] as $name) {
            mkdir("$dir/$name");
        }
        $files = [
            'white/contacts.vcf' => "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Test\r\nEMAIL:friend@example.org\r\nEND:VCARD\r\n",
            'gray/manual.domains' => "# manual\n@shop.example.org\n",
            'black/manual.list' => "offer@example.org=Shop\n",
            'black/dynamic.domains' => "*.ads.example.org\n",
        ];
        try {
            foreach ($files as $name => $contents) {
                file_put_contents("$dir/$name", $contents);
            }
            $repo = new FileRuleRepository("$dir/white", "$dir/gray", "$dir/black");
            $classifier = new Classifier($repo->all());
            self::assertSame(Verdict::Allow, $classifier->match(new MailAddress('friend@example.org'))?->verdict);
            self::assertSame(Verdict::Gray, $classifier->match(new MailAddress('a@shop.example.org'))?->verdict);
            self::assertSame(Verdict::Spam, $classifier->match(new MailAddress('offer@example.org'))?->verdict);
            self::assertSame(Verdict::Spam, $classifier->match(new MailAddress('x@y.ads.example.org'))?->verdict);
            foreach ($files as $name => $contents) {
                self::assertSame($contents, file_get_contents("$dir/$name"));
            }
            self::assertCount(4, glob("$dir/*/*"));
        } finally {
            foreach (glob("$dir/*/*") as $file) {
                unlink($file);
            }
            foreach (glob("$dir/*") as $directory) {
                rmdir($directory);
            }
            rmdir($dir);
        }
    }

    public function testVcardAddresses(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'contact');
        try {
            file_put_contents($file, "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Test\r\nEMAIL:a@example.test\r\nEMAIL:b@example.test\r\nEND:VCARD\r\n");
            self::assertSame(['a@example.test' => 'Test', 'b@example.test' => 'Test'], (new VcfReader())->readAddressesFrom($file));
        } finally {
            unlink($file);
        }
    }
}
