<?php

use ImapCleaner\Statistics\Database;
use ImapCleaner\Storage\SqliteStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

require_once __DIR__.'/TestMailbox.php';

final class CleanerTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/'.uniqid('cleaner-', true).'.sqlite';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    private function command(string $name, string ...$arguments): Process
    {
        $process = new Process([PHP_BINARY, 'imap-cleaner.php', "mailbox:$name",
            '--config', 'tests/fixtures/account.ini', ...$arguments]);
        $process->setEnv(['IMAP_CLEANER_DB' => $this->path]);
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
            self::assertSame('', file_get_contents('config/blacklist/dynamic.list'));
            self::assertSame('single@example.test', SqliteStore::read($this->path)->query('SELECT value FROM rules')->fetchColumn());
        } finally {
            $worker->stop();
        }
        TestMailbox::deliver('single@example.test', 'Again');
        $this->runScan(18081);
        self::assertEqualsCanonicalizing(['Block me', 'Again'], TestMailbox::subjects('Spam'));
    }

    private function runScan(int $port, ?string $input = null, string ...$options): void
    {
        $worker = $this->command('continuousCleaner', '--webServerPort='.$port, ...$options);
        $worker->setInput($input)->start();
        try {
            $this->waitForSleep($worker);
            self::assertStringNotContainsString('Scan failed', $worker->getOutput());
        } finally {
            $worker->stop();
        }
    }

    private function waitForSleep(Process $worker): void
    {
        self::assertTrue($worker->waitUntil(static fn ($type, $buffer) => str_contains($buffer, 'Sleeping')), $worker->getErrorOutput().$worker->getOutput());
    }

    private function markDeleted(): void
    {
        TestMailbox::deliver('foreign@example.test', 'Marked elsewhere', '-3 years');
        $imap = TestMailbox::connect();
        self::assertTrue(imap_delete($imap, '1'));
        imap_close($imap);
    }

    private function assertForeignFlagPreserved(): void
    {
        self::assertSame(['Marked elsewhere'], TestMailbox::subjects('INBOX'));
        $imap = TestMailbox::connect();
        self::assertSame([1], imap_search($imap, 'DELETED'));
        imap_close($imap);
    }

    public function testForeignFlagsSurviveCleanupAndMove(): void
    {
        TestMailbox::reset();
        $this->markDeleted();
        TestMailbox::deliver('old@example.test', 'Delete', '-2 years');
        $this->command('cleanup', TestMailbox::USER, 'INBOX')->setInput("yes\n")->mustRun();
        $this->assertForeignFlagPreserved();
        TestMailbox::deliver('fresh@example.test', 'New');
        $this->runScan(18082);
        $this->assertForeignFlagPreserved();
        self::assertSame(['New'], TestMailbox::subjects('Review'));
    }

    public function testInteractiveDryRunLeavesRulesFlagsAndStatsUntouched(): void
    {
        TestMailbox::reset();
        $this->markDeleted();
        TestMailbox::deliver('new@a.shop.co.uk', 'Unseen');
        unlink('config/blacklist/dynamic.domains');
        $this->runScan(18083, "0\n", '--dryMode', '-i');
        self::assertFileDoesNotExist($this->path);
        self::assertFileDoesNotExist('config/blacklist/dynamic.domains');
        self::assertSame([], glob('data/statsDB/'.TestMailbox::USER.'/*.json'));
        self::assertSame(['Marked elsewhere', 'Unseen'], TestMailbox::subjects('INBOX'));
        self::assertSame([], TestMailbox::subjects('Spam'));
        $imap = TestMailbox::connect();
        self::assertSame([1], imap_search($imap, 'DELETED'));
        self::assertSame([1, 2], imap_search($imap, 'UNSEEN'));
        imap_close($imap);
    }

    public function testWildcardMovesCurrentAndRemainingMessages(): void
    {
        TestMailbox::reset();
        TestMailbox::deliver('a@x.shop.co.uk', 'One');
        TestMailbox::deliver('b@a.b.shop.co.uk', 'Two');
        $this->runScan(18084, "0\n", '--interactive');
        self::assertSame('shop.co.uk', SqliteStore::read($this->path)->query("SELECT value FROM rules WHERE scope='wildcard'")->fetchColumn());
        self::assertSame([], TestMailbox::subjects('INBOX'));
        self::assertEqualsCanonicalizing(['One', 'Two'], TestMailbox::subjects('Spam'));
    }

    public function testMalformedHeadersGoToReviewAndScanContinues(): void
    {
        TestMailbox::reset();
        $imap = TestMailbox::connect();
        self::assertTrue(imap_append($imap, '{localhost:993/imap/ssl}INBOX', "Subject: No address\r\n\r\nBody"));
        imap_close($imap);
        TestMailbox::deliver('ok@example.test', 'Valid');
        $this->runScan(18085);
        self::assertEqualsCanonicalizing(['Valid', 'No address'], TestMailbox::subjects('Review'));
        self::assertSame([], TestMailbox::subjects('Spam'));
    }

    public function testFailedMoveDoesNotCountOrRemoveMail(): void
    {
        TestMailbox::reset();
        TestMailbox::deliver('new@unknown.example', 'Preserve me');
        $imap = TestMailbox::connect();
        self::assertTrue(imap_deletemailbox($imap, '{localhost:993/imap/ssl}Review'));
        imap_close($imap);
        $worker = $this->command('continuousCleaner', '--webServerPort=18087');
        $worker->start();
        try {
            $this->waitForSleep($worker);
            self::assertStringContainsString('Scan failed', $worker->getOutput());
            self::assertSame(['Preserve me'], TestMailbox::subjects('INBOX'));
            self::assertSame(0, SqliteStore::read($this->path)->query('SELECT COUNT(*) FROM statistics')->fetchColumn());
            self::assertSame('retrying', json_decode(file_get_contents('data/status.json'))->status);
        } finally {
            $worker->stop();
        }
    }

    public function testServerOutageAndRecovery(): void
    {
        TestMailbox::seed();
        $server = ['dovecot', '-c', '/app/tests/dovecot.conf'];
        (new Process([...$server, 'stop']))->mustRun();
        $worker = $this->command('continuousCleaner', '--webServerPort=18086');
        $worker->start();
        $offline = true;
        try {
            $this->waitForSleep($worker);
            self::assertStringContainsString('Scan failed', $worker->getOutput());
            self::assertSame('reconnecting', json_decode(file_get_contents('data/status.json'))->status);
            (new Process($server))->mustRun();
            $offline = false;
            $this->waitForSleep($worker);
            self::assertSame('idle', json_decode(file_get_contents('data/status.json'))->status);
            self::assertSame(['Offer'], TestMailbox::subjects('Spam'));
        } finally {
            $worker->stop();
            if ($offline) {
                (new Process($server))->mustRun();
            }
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
            self::assertSame('healthy', $status['health']);
            self::assertSame('idle', $status['status']);
            self::assertSame(20, $status['nextScan'] - $status['lastSuccessfulScan']);
            sleep(2);
            $updated = json_decode(file_get_contents($url.'backend/status/'), true, flags: JSON_THROW_ON_ERROR);
            self::assertGreaterThan($status['timestamp'], $updated['timestamp']);
            self::assertSame($status['nextScan'], $updated['nextScan']);
            $db = new Database(SqliteStore::open($this->path), $status['accounts'][0]['id']);
            $db->incrementValue('mails_blacklisted', new DateTimeImmutable('2024-02-29'), 7);
            $year = json_decode(file_get_contents($url.'backend/stats/year/?year=2024'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(7, $year['mails_blacklisted'][1]);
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
