<?php

use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Mail\MailAddress;
use ImapCleaner\Mail\Message;
use ImapCleaner\Statistics\Database;
use ImapCleaner\Storage\RuleManager;
use ImapCleaner\Storage\SqliteRuleRepository;
use ImapCleaner\Storage\SqliteStore;
use PHPUnit\Framework\TestCase;

final class RuleManagerTest extends TestCase
{
    private SqliteStore $db;
    private RuleManager $manager;

    protected function setUp(): void
    {
        $this->db = SqliteStore::open(':memory:');
        $this->db->query("INSERT INTO accounts(server,port,email,name) VALUES('a',993,'a','A'),('b',993,'b','B')");
        $this->manager = new RuleManager($this->db, 1);
    }

    private function change(array $data): void
    {
        $this->manager->change($data + ['revision' => $this->manager->listing()['revision']]);
    }

    public function testRuleComments(): void
    {
        $this->change(['action' => 'create', 'scope' => 'domain', 'verdict' => 'gray', 'value' => 'a.test',
            'comment' => "  Notes\r\nÜmlaut  "]);
        $row = $this->manager->listing()['items'][0];
        self::assertSame("Notes\nÜmlaut", $row['comment']);
        $this->change(['action' => 'edit', 'comment' => ''] + $row);
        self::assertSame('', $this->manager->listing()['items'][0]['comment']);
        $this->expectException(InvalidArgumentException::class);
        $this->change(['action' => 'edit', 'comment' => str_repeat('x', 1001)] + $row);
    }

    public function testPriorityOverlapNormalizationAndPausing(): void
    {
        $this->change(['action' => 'create', 'scope' => 'sender', 'verdict' => 'black', 'value' => 'one@new.shop.co.uk']);
        $this->change(['action' => 'create', 'scope' => 'domain', 'verdict' => 'gray', 'value' => '@New.Shop.CO.UK']);
        $this->change(['action' => 'create', 'scope' => 'wildcard', 'verdict' => 'white', 'value' => '*.shop.co.uk']);
        $this->change(['action' => 'create', 'scope' => 'domain', 'verdict' => 'black', 'value' => 'shop.co.uk']);
        $items = $this->manager->listing()['items'];
        self::assertSame([], $items[0]['conflicts']);
        self::assertEqualsCanonicalizing([1, 2], $items[1]['conflicts']);
        self::assertSame('new.shop.co.uk', $items[2]['value']);
        self::assertSame([3, 2, 1], $this->manager->test('one@new.shop.co.uk')['matches']);
        self::assertSame([4], $this->manager->test('one@shop.co.uk')['matches']);
        $this->change(['action' => 'toggle', 'id' => 3]);
        self::assertSame([2, 1], $this->manager->test('one@new.shop.co.uk')['matches']);
        self::assertSame([], $this->manager->listing()['items'][1]['conflicts']);
        self::assertCount(3, iterator_to_array((new SqliteRuleRepository($this->db, 1))->all()));
        $this->change(['action' => 'toggle', 'id' => 3]);
        $this->change(['action' => 'delete', 'id' => 2]);
        self::assertSame([3, 1], $this->manager->test('one@new.shop.co.uk')['matches']);
    }

    public function testCountersDeduplicateAndResetOnPatternChanges(): void
    {
        $repo = new SqliteRuleRepository($this->db, 1);
        $rule = Rule::domain(Verdict::Spam, 'example.org');
        $repo->save($rule, 'Original');
        $revision = $this->manager->listing()['revision'];
        $stats = new Database($this->db, 1);
        $mail = new Message(new MailAddress('one@example.org'), 'One', 'Test', new DateTimeImmutable());
        foreach ([1, 1, 2] as $uid) {
            $stats->record('INBOX', 1, $uid, $mail, Verdict::Spam, 'Spam', $rule);
        }
        $this->manager->test('one@example.org');
        $row = $this->manager->listing()['items'][0];
        self::assertSame(2, $row['hits']);
        self::assertNotNull($row['last_hit']);
        $this->manager->change(['action' => 'edit', 'display_name' => 'New', 'revision' => $revision] + $row);
        $edited = $this->manager->listing()['items'][0];
        self::assertSame(2, $edited['hits']);
        self::assertEqualsCanonicalizing(['cli', 'web'], $edited['sources']);
        $this->change(['action' => 'edit', 'value' => 'other.example.org'] + $edited);
        self::assertSame(0, $this->manager->listing()['items'][0]['hits']);
        self::assertNull($this->manager->listing()['items'][0]['last_hit']);
        self::assertSame([], $this->manager->test('one@example.org')['matches']);
    }

    public function testStaleEditCannotOverwriteAnotherSession(): void
    {
        $revision = $this->manager->listing()['revision'];
        $this->change(['action' => 'create', 'scope' => 'domain', 'value' => 'example.org', 'verdict' => 'black']);
        $this->expectException(LogicException::class);
        $this->manager->change(['revision' => $revision, 'action' => 'delete', 'id' => 1]);
    }

    public function testPublicSuffixWithSenderExceptions(): void
    {
        $this->change(['action' => 'create', 'scope' => 'wildcard', 'value' => '*.com.au', 'verdict' => 'black']);
        $this->change(['action' => 'create', 'scope' => 'sender', 'value' => 'a@shop.com.au', 'verdict' => 'gray']);
        $this->change(['action' => 'create', 'scope' => 'sender', 'value' => 'b@shop.com.au', 'verdict' => 'white']);
        self::assertSame([2, 1], $this->manager->test('a@shop.com.au')['matches']);
        self::assertSame([3, 1], $this->manager->test('b@shop.com.au')['matches']);
        self::assertSame([1], $this->manager->test('c@deep.shop.com.au')['matches']);
        self::assertSame([], $this->manager->test('c@com.au')['matches']);
    }

    public function testGlobExceptionsAndPreviewAgree(): void
    {
        $this->change(['action' => 'create', 'scope' => 'sender', 'value' => 'news@one.digital', 'verdict' => 'white']);
        $this->change(['action' => 'create', 'scope' => 'domain_glob', 'value' => '*-shop.digital', 'verdict' => 'gray']);
        $this->change(['action' => 'create', 'scope' => 'wildcard', 'value' => '*.sub.digital', 'verdict' => 'white']);
        $candidate = Rule::glob(Verdict::Spam, 'news@*.digital');
        self::assertEqualsCanonicalizing([1,2], array_column($this->manager->conflicts($candidate), 'id'));
        $this->change(['action' => 'create', 'scope' => 'address_glob', 'value' => $candidate->value, 'verdict' => 'black']);
        self::assertSame([1,4], $this->manager->test('news@one.digital')['matches']);
        self::assertSame([2,4], $this->manager->test('news@book-shop.digital')['matches']);
        self::assertEqualsCanonicalizing([1,2], $this->manager->listing()['items'][0]['conflicts']);
    }

    public function testIsolationAndInvalidRules(): void
    {
        (new SqliteRuleRepository($this->db, 2))->save(Rule::domain(Verdict::Spam, 'other.example'), '');
        foreach ([
            ['action' => 'delete', 'id' => 1],
            ['action' => 'create', 'scope' => 'sender', 'value' => 'bad@@example.org', 'verdict' => 'black'],
            ['action' => 'create', 'scope' => 'wildcard', 'value' => '*.bad..uk', 'verdict' => 'white'],
        ] as $invalid) {
            try {
                $this->change($invalid);
                self::fail('Invalid change accepted');
            } catch (InvalidArgumentException) {
                self::assertSame([], $this->manager->listing()['items']);
            }
        }
        self::assertCount(1, (new RuleManager($this->db, 2))->listing()['items']);
    }
}
