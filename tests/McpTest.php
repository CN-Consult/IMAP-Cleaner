<?php

use ImapCleaner\Mail\MailAddress;
use ImapCleaner\Mail\Message;
use ImapCleaner\Mcp\Access;
use ImapCleaner\Mcp\Server;
use ImapCleaner\Storage\MessageRepository;
use ImapCleaner\Storage\ReviewRepository;
use ImapCleaner\Storage\ReviewTriage;
use ImapCleaner\Storage\SqliteStore;
use PHPUnit\Framework\TestCase;

final class McpTest extends TestCase
{
    private SqliteStore $db;
    private Access $access;
    private Server $server;
    private string $path;

    protected function setUp(): void
    {
        $this->path = tempnam('/tmp', 'mcp-test-');
        $this->db = SqliteStore::open($this->path);
        foreach ([1, 2] as $id) {
            $this->db->query("INSERT INTO accounts VALUES(?,'localhost',993,?, 'Test', CURRENT_TIMESTAMP)", [$id, "user$id@example.test"]);
            $this->db->query("INSERT INTO account_settings(account_id,secret,mailbox,review,spam,gray,interval_seconds,mode,revision)
                VALUES(?,'secret','INBOX','Review','Spam','Graylist',20,'active','abc')", [$id]);
            $messages = new MessageRepository($this->db, $id);
            $reviews = new ReviewRepository($this->db, $id);
            foreach ([1 => 'a@a.test', 2 => 'b@sub.a.test', 3 => 'c@nota.test'] as $uid => $sender) {
                $mail = new Message(new MailAddress($sender), '', "Subject $id", new DateTimeImmutable());
                $reviews->open($messages->remember('Review', 1, $uid, $mail), "Preview $id");
            }
        }
        $this->access = new Access($this->db);
        $this->server = new Server(SqliteStore::read($this->path), 1);
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    private function grant(array $ids): string
    {
        return $this->access->change(['action' => 'create', 'accounts' => $ids, 'name' => 'Fixture'])['secret'];
    }

    private function rpc(string $method, array $params = []): ?array
    {
        return $this->server->handle((object) ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]);
    }

    private function call(string $tool, array $args = []): array
    {
        $rpc = $this->rpc('tools/call', ['name' => $tool, 'arguments' => (object) $args]);
        return $rpc['result']['structuredContent'] ?? $rpc;
    }

    public function testGrantsAndRevocation(): void
    {
        $secret = $this->grant([1]);
        $header = 'Bearer '.$secret;
        self::assertNull($this->access->authenticate($header));
        $this->access->change(['action' => 'toggle', 'enabled' => true]);
        self::assertNull($this->access->authenticate($header.'x'));
        self::assertSame(1, $this->access->authenticate($header));
        self::assertStringNotContainsString($secret, file_get_contents($this->path));
        self::assertStringNotContainsString('digest', json_encode($this->access->settings()));
        self::assertSame([1], array_column($this->call('list_accounts')['accounts'], 'id'));
        self::assertTrue($this->call('get_triage_stats', ['account_id' => 2])['result']['isError']);
        $this->db->query("UPDATE account_settings SET mode='removed',secret=NULL WHERE account_id=1");
        self::assertSame([], $this->call('list_accounts')['accounts']);
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM mcp_grants')->fetchColumn());
        $this->access->change(['action' => 'revoke', 'id' => 1]);
        self::assertNull($this->access->authenticate($header));
    }

    public function testProtocolAndReadOnlyQueue(): void
    {
        $this->grant([1, 2]);
        $this->access->change(['action' => 'toggle', 'enabled' => true]);
        $a = ['account_id' => 1];
        self::assertSame('2025-11-25', $this->rpc('initialize', ['protocolVersion' => 'future'])['result']['protocolVersion']);
        self::assertCount(7, $this->rpc('tools/list')['result']['tools']);
        self::assertNull($this->server->handle((object) ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']));
        self::assertSame(-32601, $this->rpc('unknown')['error']['code']);
        self::assertSame(-32602, $this->call('create_rule', $a)['error']['code']);
        self::assertSame(-32602, $this->call('get_triage_batch', $a + ['limit' => 51])['error']['code']);
        self::assertSame(-32602, $this->call('get_triage_batch', $a + ['other' => 1])['error']['code']);
        $context = (new ReviewRepository($this->db, 1))->context();
        (new ReviewTriage($this->db, 1, false))->change(2, $context, 0, 'needs-manual-triage', 'Private note');
        $changes = $this->db->query('SELECT total_changes()')->fetchColumn();
        self::assertSame(2, $this->call('get_triage_stats', $a)['states']['needs-triage']);
        $page = $this->call('get_triage_batch', $a + ['limit' => 1]);
        $ref = $page['items'][0]['message'];
        self::assertSame('Preview 1', $this->call('get_message_preview', $a + ['message' => $ref])['preview']);
        self::assertTrue($this->call('get_message_preview', ['account_id' => 2, 'message' => $ref])['result']['isError']);
        $next = $this->call('get_triage_batch', $a + ['after' => $page['next']]);
        self::assertNull($next['next']);
        self::assertSame(['c@nota.test'], array_column($next['items'], 'sender'));
        self::assertCount(1, $this->call('get_triage_batch', $a + ['state' => 'needs-manual-triage'])['items']);
        self::assertSame(2, $this->call('get_domain_summary', $a + ['domain' => 'a.test'])['messages']);
        self::assertSame(1, $this->call('get_sender_history', $a + ['sender' => 'b@sub.a.test'])['open']);
        self::assertSame(1, $this->call('preview_rule', $a + ['pattern' => '*.a.test'])['matches']);
        self::assertSame(1, $this->call('preview_rule', $a + ['pattern' => 'a.test'])['matches']);
        self::assertSame($changes, $this->db->query('SELECT total_changes()')->fetchColumn());
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM actions')->fetchColumn());
    }
}
