<?php

use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Mail\MailAddress;
use ImapCleaner\Mail\Message;
use ImapCleaner\Statistics\Database;
use ImapCleaner\Storage\ActivityLog;
use ImapCleaner\Storage\MessageRepository;
use ImapCleaner\Storage\ReviewRepository;
use ImapCleaner\Storage\SqliteRuleRepository;
use ImapCleaner\Storage\SqliteStore;
use PHPUnit\Framework\TestCase;

final class ActivityLogTest extends TestCase
{
    private SqliteStore $db;
    private ActivityLog $log;
    private Message $mail;

    protected function setUp(): void
    {
        $this->db = SqliteStore::open(':memory:');
        $this->db->query("INSERT INTO accounts(server,port,email,name) VALUES
            ('localhost',993,'a@example.test','A'),('localhost',993,'b@example.test','B')");
        $this->log = new ActivityLog($this->db, 1);
        $this->mail = new Message(new MailAddress('sale@a.shop.co.uk'), 'Name', 'Private subject', new DateTimeImmutable());
    }

    public function testHistoryPreservesRuleAndSeparatesScansFromReviews(): void
    {
        $stats = new Database($this->db, 1);
        $rule = Rule::domain(Verdict::Spam, '*.shop.co.uk');
        (new SqliteRuleRepository($this->db, 1))->save($rule, '');
        $stats->record('INBOX', 1, 1, $this->mail, Verdict::Spam, 'Spam', $rule);
        $this->db->query('DELETE FROM rules');
        $stats->record('INBOX', 1, 2, $this->mail, Verdict::Review, 'Review');
        (new Database($this->db, 2))->record('INBOX', 1, 1, $this->mail, Verdict::Allow, null);
        $reviews = new ReviewRepository($this->db, 1);
        $reviews->open((new MessageRepository($this->db, 1))->remember('Review', 1, 7, $this->mail), 'Secret');
        $reviews->decide($reviews->pending()[0]['id'], 'spam:once');
        $summary = $this->log->overview(7);
        self::assertSame([2, 1, 0, 1], [$summary['scanned'], $summary['spam'], $summary['pending'], $summary['queued']]);
        self::assertSame([['label' => 'a.shop.co.uk', 'hits' => 2]], $summary['domains']);
        self::assertSame('*.shop.co.uk', $summary['wildcards'][0]['label']);
        self::assertSame(1, $this->log->search(['q' => '*.SHOP', 'verdict' => 'black'])['total']);
        self::assertSame(0, $this->log->search(['q' => '%'])['total']);
        self::assertSame(0, $this->db->query("SELECT COUNT(*) FROM messages WHERE subject!='' OR display_name!=''")->fetchColumn());
        $reviews->actionState($reviews->pendingActions()[0]['id'], 'done', 'moved', 'Spam');
        self::assertSame('Spam', $this->log->search(['kind' => 'action'])['items'][0]['target']);
        self::assertSame(4, $this->log->search([])['total']);
    }

    public function testPruningPreservesQueueCountersAndDeduplication(): void
    {
        $stats = new Database($this->db, 1);
        $stats->record('INBOX', 1, 1, $this->mail, Verdict::Allow, null);
        $reviews = new ReviewRepository($this->db, 1);
        $messages = new MessageRepository($this->db, 1);
        foreach ([2, 3, 4] as $uid) {
            $reviews->open($messages->remember('Review', 1, $uid, $this->mail));
            if ($uid < 4) {
                $reviews->decide($reviews->pending()[0]['id'], 'spam:once');
            }
        }
        $reviews->actionState($reviews->pendingActions()[0]['id'], 'done', 'moved', 'Spam');
        $this->db->query("UPDATE reviews SET decided_at='2001-01-01' WHERE decision IS NOT NULL");
        $this->db->query("UPDATE events SET created_at='2001-01-01 23:59:59'");
        self::assertSame(4, $this->log->search(['from' => '2001-01-01', 'to' => '2001-01-01'])['total']);
        $this->log->prune();
        $stats->record('INBOX', 1, 1, $this->mail, Verdict::Allow, null);
        self::assertSame(0, $this->log->search([])['total']);
        self::assertNull($this->db->query('SELECT sender FROM messages WHERE uid=1')->fetchColumn());
        self::assertSame(1, $this->db->query("SELECT SUM(amount) FROM statistics WHERE metric='mails_processed'")->fetchColumn());
        self::assertSame(2, $this->db->query('SELECT COUNT(*) FROM reviews')->fetchColumn());
        self::assertSame(1, $reviews->countOpen());
        self::assertCount(1, $reviews->pendingActions());
    }

    public function testPaginationIsStableWithinOneSecond(): void
    {
        for ($i = 1; $i <= 26; $i++) {
            $this->log->write('worker', "Entry $i");
        }
        self::assertCount(25, $this->log->search([])['items']);
        self::assertSame('Entry 1', $this->log->search(['page' => 1])['items'][0]['reason']);
    }
}
