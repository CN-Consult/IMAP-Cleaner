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
            self::assertStringContainsString('UID MOVE uid=', $worker->getOutput());
            self::assertStringContainsString('ImapCommandException', $worker->getOutput());
            self::assertStringNotContainsString('test-only', $worker->getOutput());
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
            $status = json_decode(file_get_contents('data/status.json'));
            self::assertStringStartsWith('IMAP ', $status->error->reason);
            self::assertNull($status->lastConnection);
            (new Process($server))->mustRun();
            $offline = false;
            $this->waitForSleep($worker);
            $status = json_decode(file_get_contents('data/status.json'));
            self::assertNull($status->error);
            self::assertIsInt($status->lastConnection);
            $db = SqliteStore::read($this->path);
            self::assertGreaterThan(0, $db->query("SELECT COUNT(*) FROM events WHERE kind='error'")->fetchColumn());
            self::assertSame(1, $db->query("SELECT COUNT(*) FROM events WHERE reason='Scan recovered'")->fetchColumn());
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
            $db->incrementValue('mails_blacklisted', new DateTimeImmutable('2024-12-31'), 5);
            $db->incrementValue('mails_graylisted', new DateTimeImmutable('2015-01-01'), 2);
            $db->incrementValue('mails_graylisted', new DateTimeImmutable('2014-12-31'), 11);
            $year = json_decode($this->fetch($url.'backend/stats/year/?year=2024', $cookie), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(7, $year['mails_blacklisted'][1]);
            self::assertSame(range(2015, 2024), $year['annual']['labels']);
            self::assertSame([2, null, null, null, null, null, null, null, null, 0], $year['annual']['mails_graylisted']);
            self::assertSame(12, $year['annual']['mails_blacklisted'][9]);
            foreach (['adminlte/css/adminlte.min.css', 'adminlte/js/adminlte.min.js', 'external/chart.min.js'] as $asset) {
                self::assertNotEmpty($this->fetch($url.$asset, $cookie));
            }
            $stats = json_decode($this->fetch($url.'backend/stats/overview/', $cookie), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([1, 1, 1, 1], $stats['today']);
            $api = $url.'backend/activity/';
            $summary = json_decode($this->fetch($api.'?days=7', $cookie), true);
            self::assertSame([4, 1, 1], [$summary['scanned'], $summary['spam'], $summary['pending']]);
            self::assertSame('*.ads.example.test', $summary['wildcards'][0]['label']);
            $this->fetch($api, $cookie, ['q' => 'ads.example.test'], '', 403);
            self::assertSame(1, preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $this->fetch($url, $cookie), $matches));
            $result = json_decode($this->fetch($api, $cookie, ['q' => 'ads.example.test'], $matches[1]), true);
            self::assertSame(1, $result['total']);
            self::assertSame('Matched rule', $result['items'][0]['reason']);
            $this->fetch($api, $cookie, ['from' => '2025-02-29'], $matches[1], 400);
        } finally {
            $worker->stop();
        }
    }

    public function testStatisticsPreviewAndConfirmedTransfer(): void
    {
        TestMailbox::seed();
        $worker = $this->command('continuousCleaner', '--webServerPort=18098');
        $worker->start();
        try {
            $this->waitForSleep($worker);
            $url = 'http://127.0.0.1:18098/';
            $cookie = $this->login($url);
            $api = $url.'backend/transfer/?account=1';
            $this->fetch($api.'&export=1', '', expected: 401);
            self::assertSame(1, preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $this->fetch($url, $cookie), $matches));
            $files = [];
            foreach (glob(__DIR__.'/fixtures/legacy/*.json') as $path) {
                $files[] = ['name' => basename($path), 'text' => file_get_contents($path)];
            }
            $db = SqliteStore::open($this->path);
            $stats = new Database($db, 1);
            $stats->incrementValue('mails_blacklisted', new DateTimeImmutable('2024-02-29'), 7);
            $db->query("INSERT INTO accounts(server,port,email,name,imported_at) VALUES('localhost',993,'other@example.test','Other',CURRENT_TIMESTAMP)");
            $post = fn ($data, $code = 200) => json_decode($this->fetch($api, $cookie, $data, $matches[1], $code), true);
            $this->fetch($api, $cookie, ['files' => $files], '', 403);
            $raw = $post(['files' => $files]);
            self::assertSame('0024-02', $raw['rows'][0]['target']);
            self::assertTrue($raw['rows'][0]['suspect']);
            self::assertTrue($raw['rows'][1]['mismatch']);
            $post(['files' => [...$files, $files[0]]], 422);
            $post(['files' => [...$files, ['name' => '2025-01.json', 'text' => '{']]], 422);
            $data = ['files' => $files, 'correct' => true];
            $preview = $post($data);
            self::assertSame(['2024-02-28', '2024-02-29'], $preview['range']);
            self::assertSame(1, $preview['overlap']);
            self::assertSame(12, $preview['totals']['mails_whitelisted']);
            self::assertSame(17, $preview['totals']['mails_processed']);
            self::assertSame(0, $stats->getMonthSums(2024, '02')['mails_processed']);
            $post($data + ['token' => $raw['token']], 409);
            $data['token'] = $preview['token'];
            $this->fetch($url.'backend/transfer/?account=2', $cookie, $data, $matches[1], 409);
            self::assertSame(2, $post($data)['added']);
            $post($data, 409);
            self::assertSame(0, $post(['files' => $files])['added']);
            self::assertSame(10, $stats->getMonthSums(2024, '02')['mails_blacklisted']);
            self::assertSame(17, $stats->getMonthSums(2024, '02')['mails_processed']);
            $year = json_decode($this->fetch($url.'backend/stats/year/?year=2025', $cookie), true);
            self::assertSame(10, $year['annual']['mails_blacklisted'][8]);
            self::assertSame(2, $year['annual']['mails_graylisted'][8]);
            $csv = $this->fetch($api.'&export=1', $cookie);
            self::assertStringContainsString('2024-02-29,2,2,7,0,4', $csv);
            self::assertStringNotContainsString('2024-02', $this->fetch($url.'backend/transfer/?account=2&export=1', $cookie));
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

    private function waitForWorkers(Process $manager, callable $ready): array
    {
        $deadline = microtime(true) + 18;
        do {
            usleep(100000);
            if (!$manager->isRunning()) {
                break;
            }
            $states = json_decode(file_get_contents('data/status.json'), true)['workers'] ?? [];
            if (count($states) === 2 && $ready($states)) {
                return $states;
            }
        } while (microtime(true) < $deadline);
        self::fail($manager->getOutput().$manager->getErrorOutput());
    }

    public function testIndependentWorkersAndPendingMoveAfterRestart(): void
    {
        TestMailbox::seed();
        TestMailbox::seedOffice();
        $manager = new Process([PHP_BINARY, 'imap-cleaner.php', 'mailbox:continuousCleaner',
            '-n', '-c', '/tmp/accounts', '--webServerPort=18097'], env: ['IMAP_CLEANER_DB' => $this->path]);
        $offline = false;
        $rename = static function (string $from, string $to): void {
            $imap = TestMailbox::connect(user: TestMailbox::SECOND);
            $server = '{localhost:993/imap/ssl}';
            self::assertTrue(imap_renamemailbox($imap, $server.$from, $server.$to));
            imap_close($imap);
        };
        $idle = static fn ($rows) => array_column($rows, 'status') === ['idle', 'idle'];
        $manager->start();
        try {
            $states = $this->waitForWorkers($manager, $idle);
            self::assertSame([1, 2], array_column(array_column($states, 'account'), 'id'));
            self::assertSame(['Welcome'], TestMailbox::subjects('INBOX'));
            self::assertSame(['Office offer'], TestMailbox::subjects('Spam', TestMailbox::SECOND));
            self::assertSame(['Office enquiry'], TestMailbox::subjects('Review', TestMailbox::SECOND));
            $url = 'http://127.0.0.1:18097/';
            $cookie = $this->login($url);
            $read = fn ($path) => json_decode($this->fetch($url.'backend/'.$path, $cookie), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['healthy', 'healthy'], array_column($read('status/')['workers'], 'health'));
            self::assertSame([true, true], array_column($read('rules/')['accounts'], 'worker'));
            self::assertSame([1, 1, 1, 1], $read('stats/overview/?account=1')['today']);
            self::assertSame([1, 0, 1, 0], $read('stats/overview/?account=2')['today']);
            $this->fetch($url.'backend/stats/overview/?account=99', $cookie, expected: 404);
            $summary = $read('activity/?account=2');
            self::assertSame(1, $summary['activeRules']);
            self::assertSame(0, $summary['wildcardRules']);
            self::assertSame(1, $read('activity/?account=1')['wildcardRules']);
            self::assertSame(4, $summary['totals'][1]['scanned']);
            self::assertSame(2, $summary['scanned']);
            $manager->stop();
            self::assertSame('stopped', json_decode(file_get_contents('data/status.json'))->status);
            $db = SqliteStore::open($this->path);
            $reviews = new \ImapCleaner\Storage\ReviewRepository($db, 2);
            $reviews->decide($reviews->pending()[0]['id'], 'spam:once');
            TestMailbox::deliver('another@sub.ads.example.test', 'During outage');
            // Make only the second quarantine unavailable, preserving its IMAP identity.
            $rename('Review', 'Offline');
            $offline = true;
            $manager->start();
            $failed = $this->waitForWorkers($manager, static fn ($rows) => $rows[0]['status'] === 'idle' && $rows[1]['error']);
            self::assertNotNull($failed[1]['nextScan']);
            self::assertSame(['Offer', 'During outage'], TestMailbox::subjects('Spam'));
            self::assertCount(1, $reviews->pendingActions());
            $rename('Offline', 'Review');
            $offline = false;
            $this->waitForWorkers($manager, $idle);
            self::assertSame([], $reviews->pendingActions());
            $manager->stop();
            $manager->start();
            $this->waitForWorkers($manager, $idle);
            self::assertSame(['Office offer', 'Office enquiry'], TestMailbox::subjects('Spam', TestMailbox::SECOND));
            self::assertSame(['Unknown'], TestMailbox::subjects('Review'));
            self::assertSame(1, $db->query("SELECT COUNT(*) FROM events WHERE kind='action' AND account_id=2")->fetchColumn());
            self::assertSame(2, $db->query("SELECT COUNT(*) FROM events WHERE kind='classification' AND account_id=2")->fetchColumn());
        } finally {
            $manager->stop();
            if ($offline) {
                $rename('Offline', 'Review');
            }
        }
    }

    public function testManagerSurvivesExclusiveLockAndRecovers(): void
    {
        $manager = new Process(
            [PHP_BINARY, 'imap-cleaner.php', 'mailbox:continuousCleaner', '--webServerPort=18097'],
            env: ['IMAP_CLEANER_DB' => $this->path, 'IMAP_CLEANER_ENCRYPTION_PASSWORD' => 'fixture-only']
        );
        $manager->setTimeout(20);
        $manager->start();
        try {
            self::assertTrue($manager->waitUntil(static fn ($type, $buffer) => str_contains($buffer, 'Development Server')));
            $db = new PDO('sqlite:'.$this->path);
            $db->exec('BEGIN EXCLUSIVE');
            try {
                self::assertTrue($manager->waitUntil(static fn ($type, $buffer) => str_contains($buffer, 'Manager database busy')));
                self::assertTrue($manager->isRunning());
                self::assertSame('ok', $this->fetch('http://127.0.0.1:18097/health.php', ''));
            } finally {
                $db->exec('ROLLBACK');
            }
            self::assertTrue($manager->waitUntil(static fn ($type, $buffer) => str_contains($buffer, 'Manager database access recovered')));
            self::assertSame('ok', $this->fetch('http://127.0.0.1:18097/health.php', ''));
            self::assertTrue($manager->isRunning());
        } finally {
            $manager->stop();
        }
    }

    public function testSettingsFromEmptyInstallationThroughRestartAndRecovery(): void
    {
        TestMailbox::seed();
        TestMailbox::seedOffice();
        $start = function (?string $password): Process {
            $process = new Process(
                [PHP_BINARY, 'imap-cleaner.php', 'mailbox:continuousCleaner', '--webServerPort=18099'],
                env: ['IMAP_CLEANER_DB' => $this->path, 'IMAP_CLEANER_ENCRYPTION_PASSWORD' => $password ?? false]
            );
            $process->start();
            self::assertTrue($process->waitUntil(static fn ($type, $buffer) => str_contains($buffer, 'Development Server')));
            return $process;
        };
        $password = 'test-secret-2026';
        $worker = $start($password);
        try {
            $url = 'http://127.0.0.1:18099/';
            $api = $url.'backend/accounts/';
            $this->fetch($api, '', expected: 401);
            $cookie = $this->login($url);
            self::assertSame(1, preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $this->fetch($url, $cookie), $matches));
            $get = fn () => json_decode($this->fetch($api, $cookie), true);
            $post = fn ($data, $expected = 200) => json_decode($this->fetch($api, $cookie, $data, $matches[1], $expected), true);
            self::assertSame([], $get()['items']);
            $config = [
                'name' => 'Private', 'server' => 'localhost', 'port' => 993, 'password' => 'test-only',
                'mailbox' => 'INBOX', 'review' => 'Review', 'spam' => 'Spam', 'gray' => 'Graylist', 'interval_seconds' => 47,
            ];
            $first = ['email' => TestMailbox::USER] + $config;
            $this->fetch($api, $cookie, $first, '', 403);
            $test = $post(['action' => 'test'] + $first);
            self::assertEqualsCanonicalizing(['INBOX','Spam','Graylist','Review'], $test['folders']);
            self::assertSame(['move' => true, 'uidplus' => true, 'mode' => 'move'], $test['capabilities']);
            $failure = $post(['action' => 'test', 'password' => 'incorrect-secret'] + $first, 422);
            self::assertStringContainsString('authentication failed', $failure['error']);
            self::assertStringNotContainsString('incorrect-secret', $failure['error']);
            self::assertStringNotContainsString('incorrect-secret', $worker->getOutput());
            $post(['action' => 'save', 'spam' => 'Review'] + $first, 422);
            $post(['action' => 'save', 'server' => 'host/ssl'] + $first, 422);
            $post(['action' => 'save', 'scope' => 'days', 'scan_days' => 0] + $first, 422);
            $post(['action' => 'save', 'scope' => 'since', 'scan_date' => '2025-02-29'] + $first, 422);
            $post(['action' => 'save', 'scope' => 'invalid'] + $first, 422);
            $post(['action' => 'save', 'scope' => 'since', 'scan_date' => '2000-01-01'] + $first);
            $post(['action' => 'save'] + $first, 409);
            $post(['action' => 'save', 'email' => TestMailbox::SECOND, 'name' => 'Office'] + $config);
            $paused = static fn ($rows) => array_column($rows, 'status') === ['paused', 'paused'];
            $this->waitForWorkers($worker, $paused);
            self::assertSame(4, count(TestMailbox::subjects('INBOX')));
            $items = $get()['items'];
            self::assertSame('2000-01-01', $items[0]['scan_date']);
            self::assertSame('all', $items[1]['scope']);
            self::assertArrayNotHasKey('secret', $items[0]);
            self::assertStringNotContainsString('test-only', file_get_contents($this->path));
            self::assertStringNotContainsString($password, file_get_contents($this->path));
            self::assertStringNotContainsString('test-only', file_get_contents('data/status.json'));
            $post(['action' => 'save', 'name' => 'Updated'] + $items[0]);
            $post(['action' => 'mode', 'mode' => 'active'] + $items[0], 409);
            $items = $get()['items'];
            $post(['action' => 'mode', 'mode' => 'dry'] + $items[0]);
            $post(['action' => 'mode', 'mode' => 'active'] + $items[1]);
            $idle = static fn ($rows) => array_column($rows, 'status') === ['idle', 'idle'];
            $states = $this->waitForWorkers($worker, $idle);
            self::assertSame(4, $states[0]['simulation']['unknown']);
            self::assertSame(47, $states[0]['nextScan'] - $states[0]['lastSuccessfulScan']);
            self::assertTrue($states[0]['dryRun']);
            self::assertCount(4, TestMailbox::subjects('INBOX'));
            self::assertSame([], TestMailbox::subjects('INBOX', TestMailbox::SECOND));
            $db = SqliteStore::read($this->path);
            self::assertSame(0, $db->query('SELECT COUNT(*) FROM statistics WHERE account_id=1')->fetchColumn());
            $reviews = $url.'backend/reviews/?account=1';
            $queue = json_decode($this->fetch($reviews, $cookie), true);
            self::assertTrue($queue['dry']);
            self::assertCount(4, $queue['groups']);
            $uid = $queue['groups'][0][1][0];
            $preview = json_decode($this->fetch($reviews.'&id='.$uid.'&revision='.$queue['revision'], $cookie), true);
            self::assertSame('Unknown', $preview['subject']);
            self::assertSame('Synthetic test message.', $preview['preview']);
            self::assertSame([], $queue['triage']);
            $triage = ['action' => 'triage', 'context' => $queue['context'], 'id' => $uid, 'version' => 0,
                'state' => 'in-triage', 'reason' => 'Check sender'];
            $this->fetch($reviews, $cookie, $triage, '', 403);
            $this->fetch($reviews, $cookie, ['state' => 'invalid'] + $triage, $matches[1], 422);
            $this->fetch($reviews, $cookie, ['reason' => str_repeat('ä', 501)] + $triage, $matches[1], 422);
            $this->fetch($url.'backend/reviews/?account=2', $cookie, $triage, $matches[1], 409);
            $this->fetch($reviews, $cookie, $triage, $matches[1]);
            $this->fetch($reviews, $cookie, $triage, $matches[1], 409);
            $changed = json_decode($this->fetch($reviews.'&known='.$queue['revision'].'&triage=0', $cookie), true);
            self::assertSame('in-triage', $changed['triage'][$uid]['state']);
            self::assertSame('Web', $changed['triage'][$uid]['actor']);
            self::assertSame('Check sender', $changed['triage'][$uid]['reason']);
            self::assertNotEmpty($changed['triage'][$uid]['updated_at']);
            $dashboard = json_decode($this->fetch($url.'backend/activity/?account=1', $cookie), true);
            self::assertSame(['needs-triage' => 3, 'in-triage' => 1, 'needs-manual-triage' => 0], $dashboard['triage']);
            self::assertSame(0, $db->query('SELECT COUNT(*) FROM rules WHERE account_id=1')->fetchColumn());
            $payload = ['revision' => $queue['revision'], 'id' => $uid, 'choice' => 'black:*.example.test'];
            $this->fetch($reviews, $cookie, $payload, '', 403);
            foreach (['other:once', 'later', 'black:*.other.test'] as $choice) {
                $this->fetch($reviews, $cookie, ['choice' => $choice] + $payload, $matches[1], 409);
            }
            $this->fetch($url.'backend/reviews/?account=2', $cookie, $payload, $matches[1], 409);
            $urlPreview = $reviews.'&id='.$uid.'&revision=old&context=';
            $this->fetch($urlPreview.'different', $cookie, expected: 409);
            $fresh = json_decode($this->fetch($urlPreview.$queue['context'], $cookie), true);
            self::assertSame($preview, $fresh);
            $matchedIds = [];
            foreach ($queue['groups'] as [$sender, $ids]) {
                if (str_ends_with($sender, '.example.test')) {
                    array_push($matchedIds, ...$ids);
                }
            }
            sort($matchedIds, SORT_NUMERIC);
            $payload['context'] = $queue['context'];
            $payload['revision'] = 'old';
            $payload['impact'] = hash('sha256', implode(',', $matchedIds));
            $this->fetch($reviews, $cookie, ['impact' => hash('sha256', '99,100,101')] + $payload, $matches[1], 412);
            $this->fetch($reviews, $cookie, ['context' => 'different'] + $payload, $matches[1], 409);
            self::assertSame(4, json_decode($this->fetch($reviews.'&count=1', $cookie), true)['open']);
            $result = json_decode($this->fetch($reviews, $cookie, $payload, $matches[1]), true);
            self::assertSame(3, $result['matched']);
            $this->fetch($reviews, $cookie, $payload, $matches[1], 409);
            self::assertSame(1, json_decode($this->fetch($reviews.'&count=1', $cookie), true)['open']);
            $single = json_decode($this->fetch($reviews, $cookie), true);
            self::assertSame([], $single['triage']);
            $triage['id'] = $single['groups'][0][1][0];
            $triage['state'] = 'needs-manual-triage';
            $this->fetch($reviews, $cookie, $triage, $matches[1]);
            $imap = TestMailbox::connect();
            self::assertCount(4, imap_search($imap, 'UNSEEN'));
            imap_close($imap);
            self::assertSame([], TestMailbox::subjects('Review'));
            self::assertSame([], TestMailbox::subjects('Spam'));
            self::assertSame(0, $db->query('SELECT count(*) FROM messages WHERE account_id=1')->fetchColumn());
            self::assertSame(0, $db->query('SELECT SUM(hits) FROM rules WHERE account_id=1')->fetchColumn());
            self::assertSame(0, $db->query('SELECT COUNT(*) FROM statistics WHERE account_id=1')->fetchColumn());
            $secret = $db->query('SELECT secret FROM account_settings WHERE account_id=2')->fetchColumn();
            $worker->stop();
            TestMailbox::deliver('test@example.test', 'Locked', user: TestMailbox::SECOND);
            foreach ([null, 'wrong'] as $invalid) {
                $worker = $start($invalid);
                $this->waitForWorkers($worker, static fn ($rows) => array_column($rows, 'status') === ['locked','locked']);
                self::assertSame(['Locked'], TestMailbox::subjects('INBOX', TestMailbox::SECOND));
                self::assertSame($secret, $db->query('SELECT secret FROM account_settings WHERE account_id=2')->fetchColumn());
                $worker->stop();
            }
            $worker = $start($password);
            $states = $this->waitForWorkers($worker, $idle);
            self::assertSame('Updated', $states[0]['account']['accountName']);
            self::assertSame(3, $states[0]['simulation']['black']);
            self::assertSame(1, $states[0]['simulation']['unknown']);
            self::assertTrue($states[0]['dryRun']);
            self::assertSame([], TestMailbox::subjects('INBOX', TestMailbox::SECOND));
            $items = $get()['items'];
            $post(['action' => 'remove'] + $items[1], 409);
            $post(['action' => 'mode', 'mode' => 'paused'] + $items[1]);
            $this->waitForWorkers($worker, static fn ($rows) => $rows[1]['status'] === 'paused');
            $post(['action' => 'remove'] + $get()['items'][1]);
            self::assertCount(1, $get()['items']);
            self::assertNull($db->query('SELECT secret FROM account_settings WHERE account_id=2')->fetchColumn());
            $remaining = json_decode($this->fetch($reviews, $cookie), true);
            $last = $remaining['groups'][0][1][0];
            self::assertSame('needs-manual-triage', $remaining['triage'][$last]['state']);
            $triage['version'] = $remaining['triage'][$last]['version'];
            $triage['state'] = 'needs-triage';
            $triage['reason'] = '';
            $this->fetch($reviews, $cookie, $triage, $matches[1]);
            $reset = json_decode($this->fetch($reviews, $cookie), true);
            self::assertSame('needs-triage', $reset['triage'][$last]['state']);
            self::assertSame('', $reset['triage'][$last]['reason']);
            $once = ['id' => $last, 'choice' => 'allow:once', 'revision' => $reset['revision'], 'context' => $reset['context']];
            $this->fetch($reviews, $cookie, $once + ['impact' => hash('sha256', '0')], $matches[1], 412);
            $once['impact'] = hash('sha256', (string) $last);
            $this->fetch($reviews, $cookie, $once, $matches[1]);
            $this->fetch($reviews, $cookie, $once, $matches[1], 409);
            self::assertSame(0, json_decode($this->fetch($reviews.'&count=1', $cookie), true)['open']);
            $post(['action' => 'mode', 'mode' => 'paused'] + $get()['items'][0]);
            $this->fetch($reviews.'&id='.$last.'&revision='.$remaining['revision'], $cookie, null, '', 409);
            $this->fetch($reviews, $cookie, [
                'id' => $last, 'choice' => 'white:sender', 'revision' => $remaining['revision'],
            ], $matches[1], 409);
            self::assertSame(0, $db->query('SELECT count(*) FROM dry_reviews WHERE account_id=1')->fetchColumn());
        } finally {
            $worker->stop();
        }
    }

    public function testDirectoryDryRunAndExclusiveCoordinator(): void
    {
        TestMailbox::seed();
        TestMailbox::seedOffice();
        $manager = new Process([PHP_BINARY, 'imap-cleaner.php', 'mailbox:continuousCleaner',
            '-n', '-c', '/tmp/accounts', '--dryMode', '--no-web'], env: ['IMAP_CLEANER_DB' => $this->path]);
        $manager->start();
        try {
            $this->waitForWorkers($manager, static fn ($rows) => array_column($rows, 'status') === ['idle', 'idle']);
            self::assertTrue(json_decode(file_get_contents('data/status.json'))->dryRun);
            self::assertFileDoesNotExist($this->path);
            self::assertCount(4, TestMailbox::subjects('INBOX'));
            self::assertCount(2, TestMailbox::subjects('INBOX', TestMailbox::SECOND));
            $duplicate = $this->command('continuousCleaner', '--no-web');
            self::assertNotSame(0, $duplicate->run());
            self::assertStringContainsString('already running', $duplicate->getErrorOutput());
        } finally {
            $manager->stop();
        }
    }

    public function testDuplicateAccountsAreRejectedBeforeScanning(): void
    {
        $copy = '/tmp/accounts/03-duplicate.ini';
        copy('tests/fixtures/account.ini', $copy);
        try {
            $process = new Process([PHP_BINARY, 'imap-cleaner.php', 'mailbox:continuousCleaner',
                '-n', '-c', '/tmp/accounts', '--no-web'], env: ['IMAP_CLEANER_DB' => $this->path], timeout: 5);
            self::assertNotSame(0, $process->run());
            self::assertStringContainsString('Duplicate IMAP account', $process->getErrorOutput());
            self::assertSame(0, SqliteStore::read($this->path)->query('SELECT COUNT(*) FROM accounts')->fetchColumn());
        } finally {
            unlink($copy);
        }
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
            foreach (['', 'backend/status/', 'backend/stats/overview/', 'backend/reviews/', 'backend/activity/'] as $path) {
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
            self::assertSame(['*.shop.co.uk', '*.co.uk'], $detail['wildcards']);
            self::assertSame(['*.co.uk'], $detail['broad']);
            $db = SqliteStore::read($this->path);
            self::assertSame(2, $db->query('SELECT COUNT(received_at) FROM reviews')->fetchColumn());
            $triage = ['action' => 'triage', 'context' => $queue['context'], 'id' => $id,
                'version' => 0, 'state' => 'needs-manual-triage', 'reason' => 'Check this message'];
            $this->fetch($api, $cookie, $triage, $token);
            $counts = json_decode($this->fetch($url.'backend/activity/', $cookie), true)['triage'];
            self::assertSame(['needs-triage' => 1, 'in-triage' => 0, 'needs-manual-triage' => 1], $counts);
            self::assertSame(0, $db->query('SELECT COUNT(*) FROM actions')->fetchColumn());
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
            $payload['context'] = $updated['context'];
            $payload['impact'] = hash('sha256', (string) $id);
            $this->fetch($api, $cookie, $payload, $token, 412);
            self::assertSame(0, $db->query('SELECT COUNT(*) FROM actions')->fetchColumn());
            $ids = array_column($updated['items'], 'id');
            sort($ids, SORT_NUMERIC);
            $payload['impact'] = hash('sha256', implode(',', $ids));
            $this->fetch($api, $cookie, $payload, $token);
            $this->fetch($api, $cookie, $payload, $token, 409);
            $result = json_decode($this->fetch($api, $cookie), true);
            self::assertSame([], $result['triage']);
            $this->fetch($api, $cookie, $triage, $token, 409);
            self::assertSame(0, $db->query('SELECT COUNT(*) FROM review_triage')->fetchColumn());
            self::assertSame([], $result['items']);
            self::assertSame(2, $result['queued']);
            self::assertSame(0, $db->query('SELECT COUNT(preview) FROM reviews')->fetchColumn());
            self::assertSame(2, $db->query('SELECT hits FROM rules')->fetchColumn());
            self::assertSame('web', SqliteStore::read($this->path)->query('SELECT source FROM rule_sources')->fetchColumn());
            self::assertCount(2, TestMailbox::subjects('Review'));
        } finally {
            $worker->stop();
        }
    }

    public function testProtectedRuleManagementAndAtomicUploads(): void
    {
        TestMailbox::reset();
        $worker = $this->command('continuousCleaner', '--webServerPort=18093');
        $worker->start();
        try {
            $this->waitForSleep($worker);
            $url = 'http://127.0.0.1:18093/';
            $api = $url.'backend/rules/';
            $this->fetch($api, '', expected: 401);
            $cookie = $this->login($url);
            $html = $this->fetch($url, $cookie);
            self::assertSame(1, preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $html, $matches));
            $token = $matches[1];
            $list = fn () => json_decode($this->fetch($api, $cookie), true, flags: JSON_THROW_ON_ERROR);
            $create = [
                'action' => 'create', 'scope' => 'wildcard', 'verdict' => 'black',
                'value' => '*.shop.co.uk', 'revision' => $list()['revision'],
            ];
            $this->fetch($api, $cookie, $create, '', 403);
            $this->fetch($api, $cookie, $create, $token);
            $this->fetch($api, $cookie, $create, $token, 409);
            $upload = function (string $name, string $text, int $status = 200) use ($api, $cookie, $token, $list) {
                $body = '';
                foreach (['revision' => $list()['revision'], 'verdict' => 'white'] as $key => $value) {
                    $body .= "--test\r\nContent-Disposition: form-data; name=\"$key\"\r\n\r\n$value\r\n";
                }
                $body .= "--test\r\nContent-Disposition: form-data; name=\"file\"; filename=\"$name\"\r\n"
                    ."Content-Type: application/octet-stream\r\n\r\n$text\r\n--test--\r\n";
                $context = stream_context_create(['http' => [
                    'ignore_errors' => true, 'method' => 'POST', 'content' => $body,
                    'header' => ["Cookie: $cookie", "X-CSRF-Token: $token", 'Content-Type: multipart/form-data; boundary=test'],
                ]]);
                $response = file_get_contents($api, false, $context);
                self::assertStringContainsString(" $status ", http_get_last_response_headers()[0], $response);
            };
            $upload('invalid.domains', "@good.example.org\n*.bad..uk", 422);
            self::assertCount(1, $list()['items']);
            $upload('friends.vcf', "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Alice\r\nEMAIL:alice@new.shop.co.uk\r\nEND:VCARD\r\n");
            $upload('friends.list', "alice@new.shop.co.uk=Alice\n");
            $upload('trusted.domains', "@trusted.example.org\n");
            $upload('backup.json', '[{"value":"old.example.org","scope":"domain","verdict":"gray","enabled":0}]');
            $rows = $list()['items'];
            self::assertCount(4, $rows);
            self::assertSame(0, $rows[0]['enabled']);
            self::assertEqualsCanonicalizing(['vcf:friends.vcf', 'import:friends.list'], $rows[2]['sources']);
            $test = ['action' => 'test', 'sender' => 'alice@new.shop.co.uk'];
            $result = json_decode($this->fetch($api, $cookie, $test, $token), true);
            self::assertSame([$rows[2]['id'], $rows[3]['id']], $result['matches']);
            self::assertSame(0, array_sum(array_column($list()['items'], 'hits')));
            $upload('broad.domains', '*.com.au');
            self::assertTrue($list()['items'][0]['broad']);
            $upload('campaign.json', '[{"value":"news@*.digital","scope":"address_glob","verdict":"black","enabled":1},
                {"value":"*-gurus.de","scope":"domain_glob","verdict":"gray","enabled":1}]');
            self::assertSame('domain_glob', $list()['items'][0]['scope']);
            $upload('mail.globs', 'from@*.top');
            self::assertSame('address_glob', $list()['items'][0]['scope']);
            $preview = ['action' => 'preview', 'scope' => 'address_glob', 'value' => 'news@*.digital', 'verdict' => 'black'];
            self::assertTrue(json_decode($this->fetch($api, $cookie, $preview, $token), true)['has_conflicts']);
            self::assertArrayHasKey('open', json_decode($this->fetch($api, $cookie, ['action' => 'campaigns'], $token), true));
        } finally {
            $worker->stop();
        }
    }

    public function testAccountSelectionSeparatesRulesPreviewsAndDecisions(): void
    {
        TestMailbox::reset();
        TestMailbox::deliver('same@example.org', 'First account');
        $worker = $this->command('continuousCleaner', '--webServerPort=18094');
        $worker->start();
        try {
            $this->waitForSleep($worker);
            $url = 'http://127.0.0.1:18094/';
            $cookie = $this->login($url);
            preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $this->fetch($url, $cookie), $matches);
            $token = $matches[1];
            $rules = $url.'backend/rules/';
            $reviews = $url.'backend/reviews/';
            $read = fn (string $path) => json_decode($this->fetch($path, $cookie), true, flags: JSON_THROW_ON_ERROR);
            $first = $read($rules);
            self::assertCount(1, $first['accounts']);
            self::assertTrue($first['accounts'][0]['worker']);
            $db = SqliteStore::open($this->path);
            $db->query("INSERT INTO accounts(server,port,email,name,imported_at) VALUES('localhost',993,'other@example.test','Other',CURRENT_TIMESTAMP)");
            $mail = new \ImapCleaner\Mail\Message(new \ImapCleaner\Mail\MailAddress('same@example.org'), '', 'Second account', new DateTimeImmutable());
            $message = (new \ImapCleaner\Storage\MessageRepository($db, 2))->remember('Review', 1, 1, $mail);
            (new \ImapCleaner\Storage\ReviewRepository($db, 2))->open($message, 'Other preview');
            $second = $read($rules.'?account=2');
            self::assertCount(2, $second['accounts']);
            self::assertSame(2, $second['account']);
            $create = ['action' => 'create', 'scope' => 'sender', 'verdict' => 'white', 'value' => 'other@example.org', 'revision' => $second['revision']];
            $this->fetch($rules.'?account=1', $cookie, $create, $token, 409);
            $this->fetch($rules.'?account=2', $cookie, $create, $token);
            self::assertSame([], $read($rules)['items']);
            self::assertSame(2, $read($rules.'?account=2')['items'][0]['account_id']);
            $this->fetch($rules.'?account=999', $cookie, expected: 404);
            $this->fetch($reviews.'?account=abc', $cookie, expected: 404);
            $queue = $read($reviews.'?account=2');
            self::assertSame(['Second account'], array_column($queue['items'], 'subject'));
            $id = $queue['items'][0]['id'];
            self::assertSame('Other preview', $read($reviews.'?account=2&id='.$id)['preview']);
            $this->fetch($reviews.'?account=1&id='.$id, $cookie, expected: 409);
            $payload = ['revision' => $queue['revision'], 'id' => $id, 'choice' => 'black:sender'];
            $this->fetch($reviews.'?account=1', $cookie, $payload, $token, 409);
            $this->fetch($reviews.'?account=2', $cookie, $payload, $token);
            self::assertSame(1, $read($reviews.'?account=2')['queued']);
            self::assertSame(['First account'], array_column($read($reviews)['items'], 'subject'));
            self::assertSame([], $read($rules)['items']);
        } finally {
            $worker->stop();
        }
    }
}
