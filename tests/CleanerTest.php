<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

require_once __DIR__.'/TestMailbox.php';

final class CleanerTest extends TestCase
{
    private function command(string $name, string ...$arguments): Process
    {
        $process = new Process([PHP_BINARY, 'imap-cleaner.php', "mailbox:$name",
            '--config', 'tests/fixtures/account.ini', ...$arguments]);
        $process->setTimeout(15);
        return $process;
    }

    public function testListAndReset(): void
    {
        TestMailbox::seed();
        $list = $this->command('list')->mustRun()->getOutput();
        self::assertStringContainsString('INBOX (4)', $list);
        self::assertStringContainsString('Review (0)', $list);
        TestMailbox::reset();
        self::assertSame([], TestMailbox::subjects('INBOX'));
    }

    public function testCleanupHonoursAgeAndConfirmation(): void
    {
        TestMailbox::reset();
        TestMailbox::deliver('recent@example.test', 'Keep');
        TestMailbox::deliver('old@example.test', 'Old', '-2 years');
        $this->command('cleanup', TestMailbox::USER, 'INBOX', '--age=1 year')->setInput("no\n")->mustRun();
        self::assertSame(['Keep', 'Old'], TestMailbox::subjects('INBOX'));
        $this->command('cleanup', TestMailbox::USER, 'INBOX', '--age=1 year')->setInput("yes\n")->mustRun();
        self::assertSame(['Keep'], TestMailbox::subjects('INBOX'));
    }

    public function testInteractiveBlacklistPersistsAddress(): void
    {
        TestMailbox::reset();
        TestMailbox::deliver('single@example.test', 'Block me');
        $worker = $this->command('continuousCleaner', '--interactive', '--webServerPort=18081');
        // With no subdomains, the second choice blocks only this sender.
        $worker->setInput("1\n")->start();
        try {
            $ready = $worker->waitUntil(static fn ($type, $buffer) => str_contains($buffer, 'Sleeping'));
            self::assertTrue($ready, $worker->getErrorOutput().$worker->getOutput());
            self::assertSame(['Block me'], TestMailbox::subjects('Spam'));
            self::assertStringContainsString('single@example.test', file_get_contents('config/blacklist/dynamic.list'));
        } finally {
            $worker->stop();
        }
    }

    public function testContinuousCleanerAndDashboard(): void
    {
        TestMailbox::seed();
        $worker = $this->command('continuousCleaner', '--webServerPort=18080');
        $worker->start();
        try {
            $ready = $worker->waitUntil(static fn ($type, $buffer) => str_contains($buffer, 'Sleeping'));
            self::assertTrue($ready, $worker->getErrorOutput().$worker->getOutput());
            self::assertSame('', $worker->getErrorOutput());
            self::assertSame(['Welcome'], TestMailbox::subjects('INBOX'));
            self::assertSame(['Newsletter'], TestMailbox::subjects('Graylist'));
            self::assertSame(['Offer'], TestMailbox::subjects('Spam'));
            self::assertSame(['Unknown'], TestMailbox::subjects('Review'));

            $url = 'http://127.0.0.1:18080/';
            self::assertStringContainsString(TestMailbox::USER, file_get_contents($url));
            $status = json_decode(file_get_contents($url.'backend/status/'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(TestMailbox::USER, $status['accounts'][0]['email']);
            foreach (['adminlte/css/adminlte.min.css', 'adminlte/js/adminlte.min.js', 'external/chart.min.js'] as $asset) {
                self::assertNotEmpty(file_get_contents($url.$asset));
            }
            $stats = json_decode(file_get_contents($url.'backend/stats/overview/'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([1, 1, 1, 1], $stats['today']);
        } finally {
            $worker->stop();
        }
    }
}
