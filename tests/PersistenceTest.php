<?php

use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Mail\MailAddress;
use ImapCleaner\Mail\Message;
use ImapCleaner\Statistics\Database;
use ImapCleaner\Storage\AccountRepository;
use ImapCleaner\Storage\MessageRepository;
use ImapCleaner\Storage\ReviewRepository;
use ImapCleaner\Storage\SqliteRuleRepository;
use ImapCleaner\Storage\SqliteStore;
use ImapCleaner\Worker\AccountConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class PersistenceTest extends TestCase
{
    private string $root;
    private AccountConfiguration $config;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/cleaner-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $ini = file_get_contents(__DIR__.'/fixtures/account.ini');
        $ini = str_replace('config/', $this->root.'/', $ini);
        file_put_contents("$this->root/account.ini", $ini);
        $this->config = AccountConfiguration::createFromConfig(parse_ini_string($ini));
        foreach (['whitelist', 'graylist', 'blacklist', $this->config->emailAddress] as $dir) {
            mkdir("$this->root/$dir");
        }
    }

    protected function tearDown(): void
    {
        $files = new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testReviewSweepYieldsAndRechecksConcurrentChanges(): void
    {
        $path = $this->root.'/batch.sqlite';
        $db = SqliteStore::open($path);
        $id = (new AccountRepository($db))->initialize($this->config);
        $reviews = new ReviewRepository($db, $id);
        $messages = new MessageRepository($db, $id);
        $mail = new Message(new MailAddress('sender@example.org'), '', 'Test', new DateTimeImmutable());
        $db->transaction(function () use ($reviews, $messages, $mail) {
            for ($uid = 1; $uid <= 201; ++$uid) {
                $reviews->open($messages->remember('Review', 1, $uid, $mail));
            }
        });
        $other = SqliteStore::open($path);
        $other->query('PRAGMA busy_timeout=0');
        $progress = [];
        $reviews->reconcile('Review', 1, array_fill_keys(range(1, 201), true), function ($done, $total) use ($other, $id, &$progress) {
            self::assertSame(201, $total);
            $progress[] = $done;
            if ($done === 100) {
                (new SqliteRuleRepository($other, $id))->save(Rule::pattern(Verdict::Spam, 'sender@example.org'), '');
                $other->query("UPDATE reviews SET decision='missing' WHERE id=101");
            }
        });
        self::assertSame([0, 100, 200, 201], $progress);
        self::assertSame(100, $reviews->countOpen());
        self::assertCount(100, $reviews->pendingActions());
        $reviews->reconcile('Review', 1, array_fill_keys(range(1, 201), true));
        self::assertCount(200, $reviews->pendingActions());
        self::assertSame(200, $db->query('SELECT SUM(hits) FROM rules')->fetchColumn());
    }

    public function testImportPreservesSourcesAndWorkerCounters(): void
    {
        $db = SqliteStore::open(':memory:');
        $accounts = new AccountRepository($db);
        $day = new DateTimeImmutable('2024-02-29');
        $mail = new Message(new MailAddress('friend@example.org'), 'Friend', 'Hi', $day);
        $files = [
            'whitelist/a.list' => "friend@example.org=Friend\n",
            'whitelist/a.vcf' => "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Friend\r\nEMAIL:friend@example.org\r\nEND:VCARD\r\n",
            'blacklist/dynamic.domains' => "*.shop.co.uk\n",
            'graylist/manual.domains' => "@news.example.org\n",
            'cleaner@example.test/2024-02.json' => json_encode([
                'month' => '2024-02',
                'days' => ['2024-02-29' => ['mails_whitelisted' => 3, 'mails_whitelisted_values' => [$mail->uniqueIdentifier() => 1]]],
            ]),
        ];
        foreach ($files as $file => $content) {
            file_put_contents("$this->root/$file", $content);
        }
        $id = $accounts->initialize($this->config, false, $this->root);
        $stats = new Database($db, $id);
        $stats->record('INBOX', 1, 7, $mail, Verdict::Allow, null);
        $stats->incrementValue('mails_whitelisted', $day);
        $rules = new SqliteRuleRepository($db, $id);
        $rules->save(Rule::domain(Verdict::Spam, 'evil.example.org'), 'Evil');
        $accounts->initialize($this->config, true, $this->root);
        self::assertCount(4, iterator_to_array($rules->all()));
        self::assertEqualsCanonicalizing(
            ['manual:a.list', 'vcf:a.vcf', 'dynamic:dynamic.domains', 'manual:manual.domains', 'cli'],
            $db->query('SELECT source FROM rule_sources')->fetchAll(PDO::FETCH_COLUMN)
        );
        self::assertSame(4, $stats->getMonthSums(2024, '02')['mails_whitelisted']);
        foreach ($files as $file => $content) {
            self::assertSame($content, file_get_contents("$this->root/$file"));
        }
        file_put_contents("$this->root/blacklist/extra.list", "new@example.org\n");
        file_put_contents("$this->root/cleaner@example.test/2024-02.json", '{');
        $accounts->initialize($this->config, false, $this->root);
        try {
            $accounts->initialize($this->config, true, $this->root);
            self::fail('Broken import must fail');
        } catch (JsonException) {
            self::assertCount(4, iterator_to_array($rules->all()));
            self::assertSame(4, $stats->getValuesOfDay($day)['mails_whitelisted']);
        }
    }

    public function testIdentityAndReviewIsolation(): void
    {
        $db = SqliteStore::open(':memory:');
        $accounts = new AccountRepository($db);
        $id = $accounts->initialize($this->config, false, $this->root);
        $this->config->server = 'other.example.test';
        $other = $accounts->initialize($this->config, false, $this->root);
        $stats = new Database($db, $id);
        foreach ([['INBOX', 1], ['INBOX', 1], ['INBOX', 2], ['Review', 1]] as [$folder, $validity]) {
            $stats->record($folder, $validity, 1, null, Verdict::Review, 'Review');
        }
        self::assertSame(3, $db->query('SELECT COUNT(*) FROM events')->fetchColumn());
        self::assertSame(3, $db->query("SELECT SUM(amount) FROM statistics WHERE metric='mails_processed'")->fetchColumn());
        $message = (new MessageRepository($db, $id))->remember('Review', 1, 1, null);
        self::assertNotSame($message, (new MessageRepository($db, $other))->remember('Review', 1, 1, null));
        $reviews = new ReviewRepository($db, $id);
        $reviews->open($message);
        $reviews->open($message);
        self::assertCount(1, $reviews->pending());
        self::assertSame([], (new ReviewRepository($db, $other))->pending());
        $review = $reviews->pending()[0]['id'];
        $reviews->decide($review, 'spam:once');
        self::assertSame([], $reviews->pending());
        self::assertCount(1, $reviews->pendingActions());
        $this->expectException(LogicException::class);
        $reviews->decide($review, 'spam:once');
    }

    private function cli(string $db, string $operation, string ...$args): Process
    {
        return new Process([PHP_BINARY, 'imap-cleaner.php', "storage:$operation", ...$args], null, ['IMAP_CLEANER_DB' => "$this->root/$db"]);
    }

    public function testBackupRestoreAndExport(): void
    {
        $config = "$this->root/account.ini";
        file_put_contents("$this->root/blacklist/dynamic.domains", "*.shop.co.uk\n");
        $this->cli('live', 'import', '-c', $config)->mustRun();
        $db = SqliteStore::open("$this->root/live");
        $id = (new AccountRepository($db))->lookup($this->config);
        (new SqliteRuleRepository($db, $id))->save(Rule::sender(Verdict::Allow, new MailAddress('ok@example.org')), 'OK');
        $today = new DateTimeImmutable();
        (new Database($db, $id))->incrementValue('mails_unknown', $today, 9);
        $this->cli('live', 'backup', "$this->root/copy")->mustRun();
        self::assertStringNotContainsString($this->config->password, file_get_contents("$this->root/copy"));
        $this->cli('restored', 'restore', "$this->root/copy")->mustRun();
        self::assertNotSame(0, $this->cli('restored', 'restore', "$this->root/copy")->run());
        $restored = SqliteStore::read("$this->root/restored");
        self::assertSame(9, (new Database($restored, $id))->getValuesOfDay($today)['mails_unknown']);
        $this->cli('restored', 'export', '-c', $config, "$this->root/export")->mustRun();
        self::assertSame('*.shop.co.uk', trim(file_get_contents("$this->root/export/blacklist/dynamic.domains")));
        self::assertSame('ok@example.org=OK', trim(file_get_contents("$this->root/export/whitelist/dynamic.list")));
    }

    public function testRestoreVersionOneAndMigrateOnlyTheCopy(): void
    {
        $path = "$this->root/old";
        $pdo = new PDO('sqlite:'.$path);
        $pdo->exec(file_get_contents(__DIR__.'/../resources/migrations/001_initial.sql'));
        $pdo->exec('PRAGMA application_id = 0x494D4150; PRAGMA user_version = 1');
        $pdo->exec("INSERT INTO accounts(server,port,email,name) VALUES('localhost',993,'cleaner@example.test','Old')");
        $pdo->exec("INSERT INTO messages(account_id,folder,uid_validity,uid,received_at) VALUES(1,'INBOX',1,5,'2024-01-01')");
        $pdo->exec("INSERT INTO events(message_id,verdict) VALUES(1,'white')");
        $pdo = null;
        $hash = hash_file('sha256', $path);
        $this->cli('new', 'restore', $path)->mustRun();
        $db = SqliteStore::open("$this->root/new");
        self::assertSame(15, $db->query('PRAGMA user_version')->fetchColumn());
        self::assertSame('white', $db->query('SELECT verdict FROM processed')->fetchColumn());
        self::assertSame('Earlier scan · reason unavailable', $db->query('SELECT reason FROM events')->fetchColumn());
        self::assertSame('Old', $db->query('SELECT name FROM accounts')->fetchColumn());
        self::assertSame($hash, hash_file('sha256', $path));
    }
}
