<?php

use ImapCleaner\Commands\ContinuousCleaner\MailAddressLoader\VcfReader;
use ImapCleaner\Commands\ContinuousCleaner\MailAddressList;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;

final class RulesTest extends TestCase
{
    public function testRulesSurviveReload(): void
    {
        $dir = sys_get_temp_dir().'/rules-'.bin2hex(random_bytes(6));
        mkdir($dir);
        try {
            $rules = new MailAddressList(new NullOutput());
            $rules->loadAddressesFromDirectory($dir);
            $rules->addMailAddress('a@example.test');
            $rules->addDomain('news.example.test');
            $rules->addDomain('*.ads.example.test');
            $loaded = new MailAddressList(new NullOutput());
            $loaded->loadAddressesFromDirectory($dir);
            foreach (['a@example.test', 'a@news.example.test', 'a@b.c.ads.example.test', 'a@B.C.ADS.EXAMPLE.TEST', 'a@NEWS.EXAMPLE.TEST', 'a@EXAMPLE.TEST'] as $address) {
                self::assertTrue($loaded->isAddressKnown($address), $address);
            }
            foreach (['b@example.test', 'a@b.news.example.test', 'a@ads.example.test', 'a@badads.example.test'] as $address) {
                self::assertFalse($loaded->isAddressKnown($address), $address);
            }
        } finally {
            unlink($dir.'/dynamic.list');
            unlink($dir.'/dynamic.domains');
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
