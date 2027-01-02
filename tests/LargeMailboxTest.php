<?php

use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Imap\ImapServer;
use ImapCleaner\Mail\MailAddress;
use ImapCleaner\Statistics\Database;
use ImapCleaner\Storage\ScanCache;
use ImapCleaner\Storage\SqliteRuleRepository;
use ImapCleaner\Storage\SqliteStore;
use ImapCleaner\Worker\AccountConfiguration;
use ImapCleaner\Worker\MailboxScanner;
use ImapCleaner\Worker\StatusTracker;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/TestMailbox.php';

final class LargeMailboxTest extends TestCase
{
    private string $path;
    private SqliteStore $db;

    protected function tearDown(): void
    {
        if (isset($this->path)) {
            unlink($this->path);
        }
    }

    private ImapServer $server;
    private ScanCache $cache;

    protected function setUp(): void
    {
        if (!is_dir('/tmp/test-mail') || is_link('/app/data')) {
            self::markTestSkipped('Requires isolated Dovecot');
        }
        TestMailbox::reset();
        $this->path = tempnam('/tmp', 'scan-db');
        $this->db = SqliteStore::open($this->path);
        $this->db->query("INSERT INTO accounts(id,server,port,email,name) VALUES(1,'localhost',993,'cleaner@example.test','Test')");
        $this->db->query("INSERT INTO account_settings(account_id,secret,mailbox,review,spam,gray,interval_seconds,mode,revision)
            VALUES(1,'fixture','INBOX','Review','Spam','Graylist',20,'dry','abc')");
        $this->server = new ImapServer('localhost', 993, TestMailbox::USER, 'test-only');
        $this->cache = new ScanCache($this->db, 1, 'INBOX');
    }

    public function testUidPlusFallbackAndRestart(): void
    {
        foreach (['Foreign', 'Normal', 'Copied', 'Deleting', 'Unknown'] as $subject) {
            TestMailbox::deliver('test@example.test', $subject);
        }
        $journal = new \ImapCleaner\Storage\MoveJournal($this->db, 1);
        $server = new ImapServer('localhost', 993, TestMailbox::USER, 'test-only', $journal);
        $client = $server->open('INBOX');
        $extensions = new ReflectionProperty($client, 'extensions');
        $extensions->setValue($client, ['UIDPLUS']);
        self::assertSame('copy', $client->transferCapabilities()['mode']);
        [$foreign, $normal, $copied, $deleting, $unknown] = $client->unreadUids();
        $validity = $client->uidValidity;
        $client->store('\\Deleted', $foreign);
        $client->moveOne($normal, 'Spam');
        foreach ([$copied, $deleting] as $uid) {
            $journal->prepare('INBOX', $validity, $uid, 'Spam', fn () => $client->copy('Spam', $uid));
        }
        $journal->deleting('INBOX', $validity, $deleting);
        $client->store('\\Deleted', $deleting);
        try {
            $journal->prepare('INBOX', $validity, $unknown, 'Spam', fn () => throw new RuntimeException('Timeout'));
            self::fail('Expected timeout');
        } catch (RuntimeException $error) {
            self::assertSame('Timeout', $error->getMessage());
        }
        $client->disconnect();
        $client = $server->open('INBOX', true);
        self::assertCount(3, $journal->pending('INBOX', $validity));
        $client->disconnect();
        $client = $server->open('INBOX');
        self::assertCount(2, $journal->pending('INBOX', $validity));
        $client->moveOne($copied, 'Spam');
        try {
            $client->moveOne($unknown, 'Spam');
            self::fail('Ambiguous COPY was repeated');
        } catch (\ImapCleaner\Imap\ImapFailure $e) {
            self::assertStringContainsString('verification', $e->getMessage());
        }
        $client->disconnect();
        self::assertSame(['Foreign','Unknown'], TestMailbox::subjects('INBOX'));
        self::assertSame(['Normal','Copied','Deleting'], TestMailbox::subjects('Spam'));
        $client = $server->open('Spam');
        $extensions->setValue($client, ['UIDPLUS']);
        self::assertTrue($client->moveReviewed($client->activeUids()[0], 'INBOX', true));
        $client->disconnect();
        self::assertSame([$unknown], $this->server->open('INBOX', true)->unreadUids());
    }

    public function testMissingExtensionAndRejectedCopy(): void
    {
        TestMailbox::deliver('test@example.test', 'Stay');
        $journal = new \ImapCleaner\Storage\MoveJournal($this->db, 1);
        $client = (new ImapServer('localhost', 993, TestMailbox::USER, 'test-only', $journal))->open('INBOX');
        $extensions = new ReflectionProperty($client, 'extensions');
        $uid = $client->unreadUids()[0];
        foreach ([['IMAP4REV1'], ['UIDPLUS']] as $caps) {
            $extensions->setValue($client, $caps);
            try {
                $client->moveOne($uid, 'NoSuchMailbox');
                self::fail('Move must fail');
            } catch (\ImapCleaner\Imap\ImapFailure $e) {
                self::assertStringContainsString($caps === ['UIDPLUS'] ? 'UID COPY' : 'MOVE or UIDPLUS', $e->getMessage());
            }
            self::assertSame([], $journal->pending('INBOX', $client->uidValidity));
            self::assertTrue($client->isUnread($uid));
        }
        $extensions->setValue($client, ['IMAP4REV2']);
        self::assertSame('move', $client->transferCapabilities()['mode']);
        $client->disconnect();
    }

    private function candidates(): array
    {
        $client = $this->server->open('INBOX', true);
        try {
            return $this->cache->candidates($client);
        } finally {
            $client->disconnect();
        }
    }

    public function testScopeBoundaries(): void
    {
        TestMailbox::deliver('a@example.test', 'older', '-3 days');
        TestMailbox::deliver('a@example.test', 'yesterday', '-1 day');
        TestMailbox::deliver('a@example.test', 'today');
        $all = $this->candidates();
        self::assertCount(3, $all);
        $this->db->query("UPDATE account_settings SET scope='days',scan_days=1");
        self::assertSame([$all[2]], $this->candidates());
        $this->db->query("UPDATE account_settings SET scope='since',scan_date=?", [date('Y-m-d', strtotime('-1 day'))]);
        self::assertSame(array_slice($all, 1), $this->candidates());
        $this->db->query("UPDATE account_settings SET scope='new'");
        self::assertSame([], $this->candidates());
        TestMailbox::deliver('a@example.test', 'arrived', '-1 year');
        $this->cache = new ScanCache($this->db, 1, 'INBOX');
        self::assertCount(1, $this->candidates());
        $this->db->query('UPDATE account_settings SET start_validity=0');
        $this->expectException(RuntimeException::class);
        $this->candidates();
    }

    public function testOneTimeChoicesSurviveRescanAndOnlyApplyToEligibleUids(): void
    {
        $config = AccountConfiguration::createFromConfig(parse_ini_file(__DIR__.'/fixtures/account.ini'));
        $status = tempnam('/tmp', 'once');
        try {
            foreach (['Keep', 'Gray', 'Spam', 'Read elsewhere', 'Other'] as $subject) {
                TestMailbox::deliver($subject === 'Spam' ? 'broken' : 'same@example.test', $subject);
            }
            $scan = function (bool $dry) use ($config, $status) {
                $db = SqliteStore::open($this->path);
                $scanner = new MailboxScanner(
                    $config,
                    $this->server,
                    new SqliteRuleRepository($db, 1),
                    new Database($db, 1),
                    new StatusTracker($status),
                    static fn (string $line) => null,
                    null,
                    $dry,
                    cache: new ScanCache($db, 1, 'INBOX', $dry ? 'abc' : null)
                );
                $scanner->scan();
            };
            $scan(true);
            $uids = $this->candidates();
            $dry = new ImapCleaner\Storage\DryReviews($this->db, 1);
            $initial = $dry->snapshot();
            self::assertSame(5, $initial['total']);
            $triage = new ImapCleaner\Storage\ReviewTriage($this->db, 1, true);
            $triage->change($uids[2], $dry->context($initial), 0, 'needs-manual-triage', 'Unknown');
            foreach (['allow:once', 'gray:once', 'spam:once', 'spam:once'] as $i => $choice) {
                self::assertSame(1, $dry->decide($uids[$i], $dry->snapshot()['revision'], $choice));
            }
            self::assertSame([], $triage->entries());
            self::assertSame([], $this->cache->singleDecisions($initial['validity'] + 1));
            self::assertSame([], (new ScanCache($this->db, 1, 'Other'))->singleDecisions($initial['validity']));
            self::assertSame([], (new ScanCache($this->db, 2, 'INBOX'))->singleDecisions($initial['validity']));
            $dry->publish('abc', $initial['validity'], $initial['rules_hash'], $uids);
            self::assertSame(1, $dry->snapshot()['total']);
            $scan(true);
            self::assertSame(1, $dry->snapshot()['total']);
            self::assertSame($uids, $this->candidates());
            foreach (['rules', 'statistics', 'actions'] as $table) {
                self::assertSame(0, $this->db->query("SELECT COUNT(*) FROM $table")->fetchColumn());
            }
            $imap = TestMailbox::connect();
            imap_setflag_full($imap, (string) $uids[3], '\\Seen', ST_UID);
            imap_close($imap);
            $dry->decide($uids[4], $dry->snapshot()['revision'], 'black:sender');
            $this->db->query("UPDATE account_settings SET mode='active',revision='active'");
            $scan(false);
            $scan(false);
            self::assertSame([$uids[0]], $this->candidates());
            self::assertSame(['Keep','Read elsewhere'], TestMailbox::subjects('INBOX'));
            self::assertSame(['Gray'], TestMailbox::subjects('Graylist'));
            self::assertEqualsCanonicalizing(['Spam','Other'], TestMailbox::subjects('Spam'));
            self::assertSame([], TestMailbox::subjects('Review'));
            self::assertSame(1, $this->db->query('SELECT SUM(hits) FROM rules')->fetchColumn());
            self::assertSame(4, $this->db->query("SELECT SUM(amount) FROM statistics WHERE metric='mails_processed'")->fetchColumn());
        } finally {
            unlink($status);
        }
    }

    public function testUnknownSenderQuarantineRetainsSubjectAndCanMoveOnce(): void
    {
        TestMailbox::deliver('invalid', 'Quota warning');
        $imap = TestMailbox::connect();
        self::assertTrue(imap_mail_move($imap, '1', 'Review'));
        imap_expunge($imap);
        imap_close($imap);
        $config = AccountConfiguration::createFromConfig(parse_ini_file(__DIR__.'/fixtures/account.ini'));
        $worker = new ImapCleaner\Worker\ReviewProcessor($this->db, 1, $config, $this->server);
        $worker->process();
        [$row] = $worker->reviews->pending();
        self::assertNull($row['sender']);
        self::assertSame('Quota warning', $row['subject']);
        self::assertSame('invalid', $worker->reviews->detail($row['id'])['sender_issue']);
        $worker->reviews->decide($row['id'], 'gray:once');
        self::assertSame(1, $worker->process());
        self::assertSame(['Quota warning'], TestMailbox::subjects('Graylist'));
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM rules')->fetchColumn());
    }

    public function testConcurrentDryReviews(): void
    {
        $reviews = new \ImapCleaner\Storage\DryReviews($this->db, 1);
        $hash = $reviews->rulesHash();
        $messages = [];
        foreach ([1 => 'a@a.test', 2 => 'b@a.test', 3 => 'c@b.test', 4 => 'd@a.test'] as $uid => $sender) {
            $messages[$uid] = new \ImapCleaner\Mail\Message(new MailAddress($sender), '', '', new DateTimeImmutable());
        }
        $this->cache->save(42, $messages);
        $reviews->publish('abc', 42, $hash, [1, 2]);
        $initial = $reviews->snapshot();
        $reviews->publish('abc', 42, $hash, [2, 1]);
        self::assertSame($initial, $reviews->snapshot());
        $impact = new \ImapCleaner\Storage\ReviewImpact($reviews->context($initial), hash('sha256', '1,2'));
        foreach ([[1, 2, 3, 4], [1, 4]] as $ids) {
            $reviews->publish('abc', 42, $hash, $ids);
            try {
                $reviews->decide(1, $initial['revision'], 'gray:domain', $impact);
                self::fail('Changed match set accepted');
            } catch (LogicException $e) {
                self::assertSame(412, $e->getCode());
            }
            self::assertSame($hash, $reviews->rulesHash());
        }
        $reviews->publish('abc', 42, $hash, [1, 2, 3]);
        self::assertSame(2, $reviews->decide(1, $initial['revision'], 'gray:domain', $impact));
        self::assertFalse($reviews->publish('abc', 42, $hash, [1, 2, 3]));
        self::assertSame(1, $reviews->snapshot()['total']);
        $other = new \ImapCleaner\Storage\ReviewImpact($reviews->context($initial), hash('sha256', '3'));
        self::assertSame(1, $reviews->decide(3, $initial['revision'], 'white:sender', $other));
    }

    public function testReadOnlyPreviewBatchSkipsReadAndMissingMessages(): void
    {
        foreach (['First', 'Read', 'Last'] as $subject) {
            TestMailbox::deliver('sender@example.test', $subject);
        }
        $imap = TestMailbox::connect();
        $ids = imap_search($imap, 'ALL', SE_UID);
        imap_setflag_full($imap, '2', '\\Seen');
        imap_close($imap);
        $client = $this->server->open('INBOX', true);
        try {
            $previews = $client->unreadPreviews([...$ids, max($ids) + 1]);
            self::assertSame([$ids[0], $ids[2]], array_keys($previews));
            self::assertStringContainsString('Subject: Last', $previews[$ids[2]]['header']);
            self::assertStringContainsString('Synthetic test message.', $previews[$ids[0]]['body']);
            self::assertSame([$ids[0], $ids[2]], $client->unreadUids());
        } finally {
            $client->disconnect();
        }
    }

    public function testQuarantineAuthenticationUsesOnlyMatchingFolderAndValidity(): void
    {
        $password = getenv('IMAP_CLEANER_ENCRYPTION_PASSWORD');
        $trusted = getenv('IMAP_CLEANER_TRUSTED_AUTHSERV_IDS');
        putenv('IMAP_CLEANER_TRUSTED_AUTHSERV_IDS={"1":"mx.test"}');
        putenv('IMAP_CLEANER_ENCRYPTION_PASSWORD=test-only');
        try {
            $vault = ImapCleaner\Storage\AccountVault::unlock($this->db, true);
            $secret = $vault->seal('test-only', json_encode([1, 'localhost', 993, TestMailbox::USER], JSON_THROW_ON_ERROR));
            $this->db->query("UPDATE account_settings SET mode='active',secret=?", [$secret]);
            TestMailbox::deliver('a@a.test', "Fixture\r\nX-Spam-Flag: NO\r\nAuthentication-Results: mx.test; spf=pass");
            $imap = TestMailbox::connect();
            self::assertTrue(imap_mail_copy($imap, '1', 'Review'));
            imap_close($imap);
            $client = $this->server->open('Review', true);
            try {
                [$uid] = $client->unreadUids();
                $messages = new ImapCleaner\Storage\MessageRepository($this->db, 1);
                $reviews = new ImapCleaner\Storage\ReviewRepository($this->db, 1);
                foreach ([['Review', $client->uidValidity], ['Review', $client->uidValidity + 1], ['INBOX', $client->uidValidity]] as [$folder, $validity]) {
                    $reviews->open($messages->remember($folder, $validity, $uid, null), 'Cached');
                }
                $queue = new ImapCleaner\Mcp\Queue($this->db, 1, false);
                $batch = $queue->batch([], false);
                self::assertSame(['NO','unavailable','unavailable'], array_column($batch['items'], 'x_spam_flag'));
                putenv('IMAP_CLEANER_TRUSTED_AUTHSERV_IDS');
                $single = $queue->batch(['message' => $batch['items'][0]['message']], true);
                self::assertSame('NO', $single['x_spam_flag']);
                self::assertSame('not_configured', $single['authentication']['status']);
                self::assertSame(['trusted','unavailable','unavailable'], array_column(array_column($batch['items'], 'authentication'), 'status'));
                self::assertSame([$uid], $client->unreadUids());
            } finally {
                $client->disconnect();
            }
        } finally {
            putenv('IMAP_CLEANER_TRUSTED_AUTHSERV_IDS'.($trusted === false ? '' : '='.$trusted));
            putenv('IMAP_CLEANER_ENCRYPTION_PASSWORD'.($password === false ? '' : '='.$password));
        }
    }

    public function testMcpDryRunWithImapPreviews(): void
    {
        $password = getenv('IMAP_CLEANER_ENCRYPTION_PASSWORD');
        $trusted = getenv('IMAP_CLEANER_TRUSTED_AUTHSERV_IDS');
        putenv('IMAP_CLEANER_TRUSTED_AUTHSERV_IDS={"1":"mx.test"}');
        putenv('IMAP_CLEANER_ENCRYPTION_PASSWORD=test-only');
        try {
            $vault = ImapCleaner\Storage\AccountVault::unlock($this->db, true);
            $secret = $vault->seal('test-only', json_encode([1, 'localhost', 993, TestMailbox::USER], JSON_THROW_ON_ERROR));
            $this->db->query('UPDATE account_settings SET secret=?', [$secret]);
            foreach (['me@a.test', 'news@b.test', 'ads@sub.c.test', 'unknown@d.test', 'random@provider.test'] as $sender) {
                TestMailbox::deliver($sender, "Synthetic fixture\r\nX-Spam-Flag: YES\r\nX-Spam-Flag: YES\r\nAuthentication-Results: mx.test; spf=pass; dkim=none; dmarc=fail");
            }
            $client = $this->server->open('INBOX', true);
            try {
                $uids = $client->unreadUids();
                $validity = $client->uidValidity;
                $messages = [];
                foreach ($uids as $uid) {
                    $messages[$uid] = (new ImapCleaner\Mail\HeaderParser())->parse($client->readHeader($uid));
                }
                $this->cache->save($validity, $messages);
            } finally {
                $client->disconnect();
            }
            $dry = new ImapCleaner\Storage\DryReviews($this->db, 1);
            $dry->publish('abc', $validity, $dry->rulesHash(), $uids);
            $access = new ImapCleaner\Mcp\Access($this->db);
            $access->change(['action' => 'toggle', 'enabled' => true]);
            $access->change(['action' => 'create', 'accounts' => [1], 'name' => 'Dry fixture',
                'permissions' => [1 => ['manual','white:sender','gray:domain','black:wildcard','spam_once']]]);
            $server = new ImapCleaner\Mcp\Server(SqliteStore::read($this->path), 1, $this->path);
            $call = static function (string $name, array $args = []) use ($server): array {
                $params = (object) ['name' => $name, 'arguments' => (object) (['account_id' => 1] + $args)];
                $reply = $server->handle((object) ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => $params]);
                return $reply['result']['structuredContent'] ?? $reply;
            };
            $batch = $call('reserve_triage_batch');
            self::assertCount(5, $batch['items']);
            $decisions = [];
            foreach ($batch['items'] as $item) {
                self::assertSame('Synthetic fixture', $item['subject']);
                self::assertSame('YES', $item['x_spam_flag']);
                self::assertSame(['fail'], $item['authentication']['dmarc']);
                $rule = match ($item['sender']) {
                    'me@a.test' => ['verdict' => 'white', 'pattern' => 'me@a.test'],
                    'news@b.test' => ['verdict' => 'gray', 'pattern' => 'b.test'],
                    'random@provider.test' => ['action' => 'spam_once'],
                    'ads@sub.c.test' => ['verdict' => 'black', 'pattern' => '*.c.test'],
                    default => [],
                };
                $decisions[] = (object) ($rule + ['message' => $item['message'], 'reason' => 'Fixture']);
            }
            $result = $call('submit_triage_batch', ['run_id' => $batch['run_id'], 'decisions' => $decisions]);
            self::assertSame(1, $result['spam_once']);
            self::assertSame(3, $result['rules_created']);
            self::assertSame('black', $this->db->query("SELECT once_verdict FROM scan_cache WHERE sender='random@provider.test'")->fetchColumn());
            self::assertSame(3, $result['matched']);
            self::assertSame(1, $call('get_triage_stats')['states']['needs-manual-triage']);
            self::assertSame($uids, $this->candidates());
            self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM actions')->fetchColumn());
        } finally {
            putenv('IMAP_CLEANER_TRUSTED_AUTHSERV_IDS'.($trusted === false ? '' : '='.$trusted));
            putenv('IMAP_CLEANER_ENCRYPTION_PASSWORD'.($password === false ? '' : '='.$password));
        }
    }

    public function testQuarantineBatchesResumeWithIndependentProgress(): void
    {
        $config = AccountConfiguration::createFromConfig(parse_ini_file(__DIR__.'/fixtures/account.ini'));
        $status = tempnam('/tmp', 'quarantine');
        try {
            $imap = TestMailbox::connect('Review');
            for ($i = 1; $i <= 503; ++$i) {
                $sender = $i === 503 ? 'unknown' : 'blocked';
                self::assertTrue(imap_append(
                    $imap,
                    '{localhost:993/imap/ssl}Review',
                    "From: $sender@example.test\r\nSubject: Mail $i\r\nDate: ".date(DATE_RFC2822)."\r\n\r\nTest\r\n"
                ));
            }
            imap_close($imap);
            $rules = new SqliteRuleRepository($this->db, 1);
            $rules->save(Rule::pattern(Verdict::Spam, 'blocked@example.test'), '');
            $tracker = new StatusTracker($status);
            $tracker->progress(220, 47268);
            $logs = [];
            $log = static function (string $line) use (&$logs) {
                $logs[] = $line;
            };
            $server = new ImapServer('localhost', 993, TestMailbox::USER, 'test-only', new \ImapCleaner\Storage\MoveJournal($this->db, 1));
            $worker = new ImapCleaner\Worker\ReviewProcessor($this->db, 1, $config, $server, $tracker, log: $log);
            self::assertSame(200, $worker->processBatch());
            self::assertContains('Quarantine sync 500/503, 3 remaining', $logs);
            $state = json_decode(file_get_contents($status), true);
            self::assertSame(['done' => 220, 'total' => 47268], $state['progress']);
            self::assertSame(['stage' => 'moves', 'done' => 200, 'total' => 200], $state['reviewProgress']);
            self::assertSame(3, $state['quarantineRemaining']);
            self::assertCount(299, $worker->reviews->pendingActions());
            self::assertSame(1, $worker->reviews->countOpen());

            // Simulate a restart. Existing previews and queued moves must survive the next slice.
            $worker = new ImapCleaner\Worker\ReviewProcessor($this->db, 1, $config, $server, new StatusTracker($status), log: $log);
            self::assertSame(200, $worker->processBatch());
            self::assertContains('Quarantine sync 303/303, 0 remaining', $logs);
            self::assertCount(102, $worker->reviews->pendingActions());
            self::assertSame(102, $worker->processBatch());
            self::assertSame(0, $worker->processBatch());
            self::assertSame(1, $worker->reviews->countOpen());
            self::assertSame(['Mail 503'], TestMailbox::subjects('Review'));
            self::assertCount(502, TestMailbox::subjects('Spam'));
            self::assertSame(502, $this->db->query('SELECT SUM(hits) FROM rules')->fetchColumn());
        } finally {
            unlink($status);
        }
    }

    public function testLargeDryRun(): void
    {
        $time = time();
        for ($i = 1; $i <= 15000; ++$i) {
            $path = "/tmp/test-mail/Maildir/new/$time.M$i.test";
            file_put_contents($path, "From: sender@example.test\nSubject: Test $i\nDate: ".date(DATE_RFC2822)."\n\nSynthetic.\n");
            chown($path, 10001);
        }
        $config = AccountConfiguration::createFromConfig(parse_ini_file(__DIR__.'/fixtures/account.ini'));

        $status = tempnam('/tmp', 'scan');
        try {
            foreach (['unknown', 'black'] as $expected) {
                $this->db = SqliteStore::open($this->path);
                $rules = new SqliteRuleRepository($this->db, 1);
                $tracker = new StatusTracker($status);
                $scanner = new MailboxScanner(
                    $config,
                    $this->server,
                    $rules,
                    new Database($this->db, 1),
                    $tracker,
                    static fn (string $line) => null,
                    null,
                    true,
                    cache: new ScanCache($this->db, 1, 'INBOX', 'abc')
                );
                $start = microtime(true);
                $scanner->scan();
                if (getenv('SCAN_TIMINGS')) {
                    fwrite(STDERR, sprintf("15k %s %.3fs\n", $expected, microtime(true) - $start));
                }
                $tracker->schedule(20, 'idle');
                $result = json_decode(file_get_contents($status), true);
                self::assertSame(15000, $result['simulation'][$expected]);
                self::assertSame(['done' => 15000, 'total' => 15000], $result['progress']);
                self::assertSame(15000, $this->db->query('SELECT COUNT(*) FROM scan_cache')->fetchColumn());
                $queue = new \ImapCleaner\Storage\DryReviews($this->db, 1);
                $scan = $queue->snapshot();
                self::assertSame($result['simulation']['unknown'], $scan['total']);
                if ($expected === 'unknown') {
                    self::assertCount(15000, $queue->groups($scan['revision'])[0][1]);
                    $this->db->query("CREATE TRIGGER no_refetch BEFORE INSERT ON scan_cache BEGIN SELECT RAISE(FAIL,'Repeated header fetch'); END");
                    $rules->save(Rule::sender(Verdict::Spam, new MailAddress('sender@example.test')), '');
                }
            }
            self::assertCount(15000, $this->candidates());
            self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM statistics')->fetchColumn());
            self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM reviews')->fetchColumn());
        } finally {
            unlink($status);
            TestMailbox::reset();
        }
    }
}
