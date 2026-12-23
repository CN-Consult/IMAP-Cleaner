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
        foreach (glob($this->path.'-reviews-*') as $lock) {
            unlink($lock);
        }
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    private function command(string $name, string ...$arguments): Process
    {
        $name = str_contains($name, ':') ? $name : "mailbox:$name";
        $process = new Process([PHP_BINARY, 'imap-cleaner.php', $name,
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

    private function login(string $url): string
    {
        $context = stream_context_create(['http' => [
            'method' => 'POST', 'follow_location' => 0,
            'header' => 'Content-Type: application/x-www-form-urlencoded',
            'content' => http_build_query(['password' => getenv('IMAP_CLEANER_WEB_PASSWORD')]),
        ]]);
        file_get_contents($url, false, $context);
        $headers = implode("\n", http_get_last_response_headers());
        self::assertMatchesRegularExpression('/303 See Other/i', $headers);
        self::assertSame(1, preg_match('/Set-Cookie: (cleaner_session=[^;]+)/i', $headers, $matches));
        return $matches[1];
    }

    private function fetch(string $url, string $cookie, ?array $payload = null, string $token = '', int $expected = 200): string
    {
        $options = ['ignore_errors' => true, 'header' => ["Cookie: $cookie"]];
        if ($payload !== null) {
            $options['method'] = 'POST';
            $options['header'][] = "X-CSRF-Token: $token";
            $options['header'][] = 'Content-Type: application/json';
            $options['content'] = json_encode($payload);
        }
        $text = file_get_contents($url, false, stream_context_create(['http' => $options]));
        self::assertStringContainsString(" $expected ", http_get_last_response_headers()[0], substr($text, 0, 200));
        return $text;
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
            $cookie = $this->login($url);
            self::assertStringContainsString(TestMailbox::USER, $this->fetch($url, $cookie));
            $status = json_decode($this->fetch($url.'backend/status/', $cookie), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(TestMailbox::USER, $status['accounts'][0]['email']);
            self::assertSame('healthy', $status['health']);
            self::assertSame('idle', $status['status']);
            self::assertSame(20, $status['nextScan'] - $status['lastSuccessfulScan']);
            sleep(2);
            $updated = json_decode($this->fetch($url.'backend/status/', $cookie), true, flags: JSON_THROW_ON_ERROR);
            self::assertGreaterThan($status['timestamp'], $updated['timestamp']);
            self::assertSame($status['nextScan'], $updated['nextScan']);
            $db = new Database(SqliteStore::open($this->path), $status['accounts'][0]['id']);
            $db->incrementValue('mails_blacklisted', new DateTimeImmutable('2024-02-29'), 7);
            $year = json_decode($this->fetch($url.'backend/stats/year/?year=2024', $cookie), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(7, $year['mails_blacklisted'][1]);
            foreach (['adminlte/css/adminlte.min.css', 'adminlte/js/adminlte.min.js', 'external/chart.min.js'] as $asset) {
                self::assertNotEmpty($this->fetch($url.$asset, $cookie));
            }
            $stats = json_decode($this->fetch($url.'backend/stats/overview/', $cookie), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([1, 1, 1, 1], $stats['today']);
        } finally {
            $worker->stop();
        }
    }

    public function testReviewWildcardSurvivesRestartAndRunsOnlyOnce(): void
    {
        TestMailbox::reset();
        TestMailbox::deliver('one@x.shop.co.uk', 'First');
        TestMailbox::deliver('two@y.shop.co.uk', 'Second');
        $this->runScan(18090, null, '--no-web');
        self::assertSame('stopped', json_decode(file_get_contents('data/status.json'))->status);
        $list = $this->command('review:list')->mustRun()->getOutput();
        self::assertStringContainsString('First', $list);
        self::assertStringContainsString('Second', $list);
        self::assertStringContainsString('Open: 2', $list);
        $result = $this->command('review:interactive')->setInput("0\n")->mustRun()->getOutput();
        self::assertStringContainsString('Open: 0 / Queued: 2', $result);
        $this->runScan(18090, null, '--no-web');
        self::assertEqualsCanonicalizing(['First', 'Second'], TestMailbox::subjects('Spam'));
        self::assertSame([], TestMailbox::subjects('Review'));
        $db = SqliteStore::open($this->path);
        // Model a crash after a successful MOVE, before the completion update.
        $db->query("UPDATE actions SET state='running',outcome=NULL");
        self::assertStringContainsString('Moved: 0', $this->command('review:process')->mustRun()->getOutput());
        self::assertSame(2, $db->query("SELECT COUNT(*) FROM actions WHERE state='done' AND outcome='missing'")->fetchColumn());
        self::assertCount(2, TestMailbox::subjects('Spam'));
    }

    public function testReleaseOnceAndDeferWithoutRule(): void
    {
        TestMailbox::reset();
        TestMailbox::deliver('release@example.org', 'Release me');
        $this->runScan(18090, null, '--no-web');
        $output = $this->command('review:interactive')->setInput("8\n")->mustRun()->getOutput();
        self::assertStringContainsString('Open: 1 / Queued: 0', $output);
        $this->command('review:interactive')->setInput("7\n")->mustRun();
        $this->command('review:process')->mustRun();
        $this->runScan(18090, null, '--no-web');
        self::assertSame(['Release me'], TestMailbox::subjects('INBOX'));
        self::assertSame([], TestMailbox::subjects('Review'));
        self::assertSame(0, SqliteStore::read($this->path)->query('SELECT COUNT(*) FROM rules')->fetchColumn());
    }

    public function testExternalChangeAndStaleValidityCannotMoveAnotherMail(): void
    {
        TestMailbox::reset();
        TestMailbox::deliver('check@example.org', 'Original');
        $this->runScan(18090, null, '--no-web');
        $this->command('review:interactive')->setInput("6\n")->mustRun();
        $db = SqliteStore::open($this->path);
        $db->query("UPDATE messages SET uid_validity=uid_validity+1 WHERE folder='Review'");
        $this->command('review:process')->mustRun();
        self::assertSame(['Original'], TestMailbox::subjects('Review'));
        self::assertSame([], TestMailbox::subjects('Spam'));
        $imap = TestMailbox::connect('Review');
        self::assertTrue(imap_delete($imap, '1'));
        imap_close($imap);
        $this->command('review:process')->mustRun();
        self::assertStringContainsString('Open: 0', $this->command('review:list')->mustRun()->getOutput());
        self::assertSame(['Original'], TestMailbox::subjects('Review'));
    }

    public function testActionRetryAndPermanentRelease(): void
    {
        TestMailbox::reset();
        TestMailbox::deliver('blocked@example.org', 'Spam');
        $this->runScan(18090, null, '--no-web');
        $this->command('review:interactive')->setInput("6\n")->mustRun();
        $imap = TestMailbox::connect();
        $folder = '{localhost:993/imap/ssl}Spam';
        self::assertTrue(imap_deletemailbox($imap, $folder));
        self::assertNotSame(0, $this->command('review:process')->run());
        self::assertSame('failed', SqliteStore::read($this->path)->query('SELECT state FROM actions')->fetchColumn());
        self::assertTrue(imap_createmailbox($imap, $folder));
        imap_close($imap);
        $this->command('review:process')->mustRun();
        self::assertSame(['Spam'], TestMailbox::subjects('Spam'));
        TestMailbox::deliver('friend@example.org', 'Friend');
        $this->runScan(18090, null, '--no-web');
        $this->command('review:interactive')->setInput("5\n")->mustRun();
        $this->command('review:process')->mustRun();
        TestMailbox::deliver('friend@example.org', 'Friend again');
        $this->runScan(18090, null, '--no-web');
        self::assertSame(['Friend', 'Friend again'], TestMailbox::subjects('INBOX'));
    }

    public function testSeparateDashboardAndWorker(): void
    {
        TestMailbox::seed();
        $worker = $this->command('continuousCleaner', '--no-web', '--webServerPort=18091');
        $web = new Process([PHP_BINARY, 'imap-cleaner.php', 'dashboard:serve', '--port=18091']);
        $web->setEnv(['IMAP_CLEANER_DB' => $this->path]);
        $worker->start();
        try {
            $this->waitForSleep($worker);
            self::assertStringNotContainsString('Starting webserver', $worker->getOutput());
            $web->start();
            self::assertTrue($web->waitUntil(static fn ($type, $buffer) => str_contains($buffer, 'Development Server')));
            $cookie = $this->login('http://127.0.0.1:18091/');
            $url = 'http://127.0.0.1:18091/backend/status/';
            self::assertSame('idle', json_decode($this->fetch($url, $cookie))->status);
            $worker->stop();
            self::assertSame('stopped', json_decode($this->fetch($url, $cookie))->status);
            self::assertTrue($web->isRunning());
        } finally {
            $worker->stop();
            $web->stop();
        }
    }

    public function testProtectedReviewApi(): void
    {
        TestMailbox::reset();
        TestMailbox::deliver('one@a.shop.co.uk', 'First');
        TestMailbox::deliver('two@b.shop.co.uk', 'Second');
        $worker = $this->command('continuousCleaner', '--webServerPort=18092');
        $worker->start();
        try {
            $this->waitForSleep($worker);
            $url = 'http://127.0.0.1:18092/';
            $api = $url.'backend/reviews/';
            foreach (['', 'backend/status/', 'backend/stats/overview/', 'backend/reviews/'] as $path) {
                $this->fetch($url.$path, '', expected: 401);
            }
            $cookie = $this->login($url);
            $html = $this->fetch($url, $cookie);
            self::assertSame(1, preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $html, $matches));
            $token = $matches[1];
            $queue = json_decode($this->fetch($api, $cookie), true);
            self::assertCount(2, $queue['items']);
            $id = $queue['items'][0]['id'];
            $detail = json_decode($this->fetch($api.'?id='.$id, $cookie), true);
            self::assertSame('Synthetic test message.', $detail['preview']);
            self::assertSame(['*.shop.co.uk'], $detail['wildcards']);
            $db = SqliteStore::read($this->path);
            self::assertSame(2, $db->query('SELECT COUNT(received_at) FROM reviews')->fetchColumn());
            $imap = TestMailbox::connect('Review');
            self::assertSame([1, 2], imap_search($imap, 'UNSEEN'));
            imap_close($imap);
            $payload = ['revision' => $queue['revision'], 'id' => $id, 'choice' => 'later'];
            $this->fetch($api, $cookie, $payload, '', 403);
            $this->fetch($api, $cookie, $payload, $token);
            $payload['choice'] = 'black:*.shop.co.uk';
            $this->fetch($api, $cookie, $payload, $token, 409);
            $updated = json_decode($this->fetch($api, $cookie), true);
            self::assertSame($id, $updated['items'][1]['id']);
            $payload['revision'] = $updated['revision'];
            $this->fetch($api, $cookie, $payload, $token);
            $this->fetch($api, $cookie, $payload, $token, 409);
            $result = json_decode($this->fetch($api, $cookie), true);
            self::assertSame([], $result['items']);
            self::assertSame(2, $result['queued']);
            self::assertSame(0, $db->query('SELECT COUNT(preview) FROM reviews')->fetchColumn());
            self::assertSame('web', SqliteStore::read($this->path)->query('SELECT source FROM rule_sources')->fetchColumn());
            self::assertCount(2, TestMailbox::subjects('Review'));
        } finally {
            $worker->stop();
        }
    }
}
