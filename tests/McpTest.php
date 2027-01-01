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
        $this->server = new Server(SqliteStore::read($this->path), 1, $this->path);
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

    private function writable(): void
    {
        $this->access->change(['action' => 'create', 'accounts' => [1,2], 'name' => 'Client',
            'permissions' => [1 => ['manual','black:sender','gray:domain','white:wildcard']]]);
        $this->access->change(['action' => 'toggle', 'enabled' => true]);
    }

    public function testReleaseOnlyOwnPendingMessagesAndKeepDecisions(): void
    {
        $this->writable();
        $a = ['account_id' => 1];
        $batch = $this->call('reserve_triage_batch', $a);
        $run = $a + ['run_id' => $batch['run_id']];
        $this->call('submit_triage_batch', $run + ['decisions' => [
            (object) ['message' => $batch['items'][0]['message'], 'verdict' => 'black', 'pattern' => 'a@a.test', 'reason' => 'Spam'],
            (object) ['message' => $batch['items'][1]['message'], 'reason' => 'Unknown'],
        ]]);
        self::assertSame(1, $this->call('list_triage_runs', $a)['runs'][0]['remaining']);
        self::assertTrue($this->call('release_triage_batch', ['account_id' => 2] + $run)['result']['isError']);
        $this->access->change(['action' => 'create', 'accounts' => [1], 'name' => 'Other', 'permissions' => [1 => ['manual']]]);
        $owner = $this->server;
        $this->server = new Server(SqliteStore::read($this->path), 2, $this->path);
        self::assertSame([], $this->call('list_triage_runs', $a)['runs']);
        self::assertTrue($this->call('release_triage_batch', $run)['result']['isError']);
        self::assertTrue($this->call('preview_rule', $run + ['pattern' => 'nota.test'])['result']['isError']);
        $this->server = $owner;
        self::assertSame(1, $this->call('release_triage_batch', $run)['released']);
        self::assertTrue($this->call('release_triage_batch', $run)['result']['isError']);
        self::assertSame([], $this->call('list_triage_runs', $a)['runs']);
        self::assertSame(['needs-triage' => 1, 'in-triage' => 0, 'needs-manual-triage' => 1], $this->call('get_triage_stats', $a)['states']);
        self::assertCount(2, $this->access->runs()[0]['decisions']);
        self::assertCount(1, $this->call('reserve_triage_batch', $a)['items']);
        $this->db->query("INSERT INTO rules(account_id,verdict,scope,value) VALUES(1,'white','domain','a.test'),(2,'gray','domain','a.test')");
        $history = $this->call('get_sender_history', $a + ['sender' => 'a@a.test']);
        self::assertSame('white', $history['current_verdict']);
        self::assertSame('a.test', $history['effective_rule']['pattern']);
        self::assertCount(1, $history['other_matches']);
        $spam = $history['other_matches'][0];
        self::assertSame(['mcp:'.$run['run_id']], $spam['sources']);
        self::assertNotEmpty($spam['created_at']);
        self::assertSame('Client', $spam['creator']);
        self::assertSame(['Spam'], array_column($spam['decisions'], 'reason'));
    }

    public function testRulePreviewChecksLeaseManualAndOverlappingRules(): void
    {
        $this->writable();
        $a = ['account_id' => 1];
        $batch = $this->call('reserve_triage_batch', $a + ['limit' => 2]);
        $run = $a + ['run_id' => $batch['run_id']];
        $this->call('reserve_triage_batch', $a);
        $this->call('mark_for_manual_triage', $run + ['message' => $batch['items'][0]['message'], 'reason' => 'Unknown']);
        $pattern = ['pattern' => '*.test'];
        $preview = $this->call('preview_rule', $run + $pattern);
        self::assertTrue($preview['has_conflicts']);
        self::assertSame(3, $preview['matches']);
        self::assertSame(['manual' => 1, 'other_reservations' => 1, 'rules' => []], $preview['conflicts']);
        self::assertSame(2, $this->call('preview_rule', $a + $pattern)['conflicts']['other_reservations']);
        self::assertFalse($this->call('preview_rule', $run + ['pattern' => '*.a.test'])['has_conflicts']);
        $this->db->query("INSERT INTO rules(account_id,verdict,scope,value,enabled) VALUES
            (1,'white','sender','other@deep.sub.a.test',1),(1,'black','wildcard','a.test',0),
            (1,'gray','domain','a.test',1),(2,'white','domain','sub.a.test',1)");
        $preview = $this->call('preview_rule', $run + ['pattern' => '*.a.test']);
        self::assertSame(['duplicate','overlap'], array_column($preview['conflicts']['rules'], 'type'));
        self::assertFalse($this->call('preview_rule', $run + ['pattern' => '*.a.test', 'verdict' => 'white'])['has_conflicts']);
        $this->db->query("UPDATE mcp_runs SET expires_at=CURRENT_TIMESTAMP");
        self::assertSame([], $this->call('list_triage_runs', $a)['runs']);
        self::assertTrue($this->call('release_triage_batch', $run)['result']['isError']);
    }

    public function testSpamOnceIsScopedAndDoesNotLearnOrAffectOtherMail(): void
    {
        $this->access->change(['action' => 'create', 'accounts' => [1,2], 'name' => 'Client',
            'permissions' => [1 => ['spam_once'], 2 => ['manual']]]);
        $this->access->change(['action' => 'toggle', 'enabled' => true]);
        $tools = array_column($this->rpc('tools/list')['result']['tools'], 'name');
        self::assertContains('spam_once', $tools);
        self::assertNotContains('create_rule', $tools);
        $this->db->query("UPDATE messages SET sender='shared@provider.test'");
        foreach ([2,1] as $account) {
            $a = ['account_id' => $account];
            $batch = $this->call('reserve_triage_batch', $a);
            $run = $a + ['run_id' => $batch['run_id']];
            $single = ['message' => $batch['items'][0]['message'], 'reason' => 'One phishing message'];
            $item = $single + ['action' => 'spam_once'];
            if ($account === 2) {
                self::assertTrue($this->call('spam_once', $run + $single)['result']['isError']);
                self::assertTrue($this->call('submit_triage_batch', $run + ['decisions' => [(object) $item]])['result']['isError']);
                continue;
            }
            $bad = (object) ($item + ['pattern' => 'provider.test', 'verdict' => 'black']);
            self::assertSame(-32602, $this->call('submit_triage_batch', $run + ['decisions' => [$bad]])['error']['code']);
            self::assertSame(1, $this->call('spam_once', $run + $single)['spam_once']);
            self::assertTrue($this->call('spam_once', $run + $single)['result']['isError']);
            self::assertSame(2, $this->call('get_triage_stats', $a)['open']);
        }
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM rules')->fetchColumn());
        self::assertSame(['spam:once'], array_column((new ReviewRepository($this->db, 1))->pendingActions(), 'decision'));
        self::assertSame([], (new ReviewRepository($this->db, 2))->pendingActions());
        self::assertSame(1, $this->access->runs()[0]['decisions'][0]['spam_once']);
    }

    public function testMixedBatchAndAddressGlobPermissions(): void
    {
        $this->access->change(['action' => 'create', 'accounts' => [1], 'name' => 'Client',
            'permissions' => [1 => ['manual','black:address_glob','spam_once']]]);
        $this->access->change(['action' => 'toggle', 'enabled' => true]);
        $a = ['account_id' => 1];
        $this->db->query("UPDATE messages SET sender='news@one.digital' WHERE uid=1");
        $this->db->query("UPDATE messages SET sender='news@two.digital' WHERE uid=2");
        $batch = $this->call('reserve_triage_batch', $a);
        $run = $a + ['run_id' => $batch['run_id']];
        $decisions = array_map(static fn ($row) => (object) ['message' => $row['message'], 'reason' => 'Example'], $batch['items']);
        $decisions[0]->verdict = 'black';
        $decisions[0]->pattern = 'one*.digital';
        $decisions[1]->action = 'spam_once';
        $submit = fn () => $this->call('submit_triage_batch', $run + ['decisions' => $decisions]);
        self::assertTrue($submit()['result']['isError']);
        $decisions[0]->pattern = 'news@*.digital';
        self::assertTrue($submit()['result']['isError']);
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM mcp_decisions')->fetchColumn());
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM rules')->fetchColumn());
        $decisions[0]->pattern = 'news@o*.digital';
        $result = $submit();
        self::assertSame(1, $result['spam_once']);
        self::assertSame(1, $result['manual']);
        self::assertSame(1, $result['rules_created']);
        self::assertSame('address_glob', $this->db->query('SELECT scope FROM rules')->fetchColumn());
    }

    public function testCampaignEvidenceIsScopedAndReadOnly(): void
    {
        $this->grant([1]);
        $this->access->change(['action' => 'toggle', 'enabled' => true]);
        $a = ['account_id' => 1];
        $this->db->query("UPDATE messages SET sender='news@shop'||id||'.digital'");
        $this->db->query("INSERT INTO events(account_id,message_id,kind,verdict,reason)
            SELECT account_id,id,'classification','black','Fixture' FROM messages");
        $this->db->query("INSERT INTO rules(account_id,scope,verdict,value)
            SELECT account_id,'domain','black','shop'||id||'.digital' FROM messages");
        $changes = $this->db->query('SELECT total_changes()')->fetchColumn();
        $result = $this->call('find_domain_patterns', $a);
        foreach (['open','retained'] as $source) {
            $patterns = array_column($result[$source], null, 'pattern');
            self::assertSame(3, $patterns['news@*.digital']['distinct_domains']);
            self::assertSame(3, $patterns['news@*.digital']['messages']);
        }
        $preview = $this->call('preview_rule', $a + ['pattern' => 'news@*.digital', 'include_previews' => true]);
        self::assertSame(3, $preview['retained_matches']);
        self::assertSame(3, $preview['distinct_domains']);
        self::assertSame(['Subject 1'], array_values(array_unique(array_column($preview['examples'], 'subject'))));
        $groups = $this->call('suggest_rule_consolidations', $a)['suggestions'];
        self::assertSame(3, array_column($groups, 'rule_count', 'pattern')['news@*.digital']);
        self::assertSame($changes, $this->db->query('SELECT total_changes()')->fetchColumn());
    }

    public function testMultiListRun(): void
    {
        $this->writable();
        self::assertCount(15, $this->rpc('tools/list')['result']['tools']);
        self::assertTrue($this->call('reserve_triage_batch', ['account_id' => 2])['result']['isError']);
        $a = ['account_id' => 1];
        $batch = $this->call('reserve_triage_batch', $a);
        self::assertCount(3, $batch['items']);
        self::assertSame([], $this->call('reserve_triage_batch', $a)['items']);
        $run = $a + ['run_id' => $batch['run_id']];
        $items = [];
        foreach (['black' => 'a@a.test', 'white' => '*.a.test', 'gray' => 'nota.test'] as $verdict => $pattern) {
            $items[] = (object) ['message' => $batch['items'][count($items)]['message'], 'verdict' => $verdict, 'pattern' => $pattern, 'reason' => 'Test'];
        }
        $items[2]->verdict = 'black';
        self::assertTrue($this->call('submit_triage_batch', $run + ['decisions' => $items])['result']['isError']);
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM rules')->fetchColumn());
        $items[2]->verdict = 'gray';
        $result = $this->call('submit_triage_batch', $run + ['decisions' => $items]);
        self::assertSame(3, $result['matched']);
        self::assertSame(['black:rule','white:rule','gray:rule'], $this->db->query('SELECT decision FROM reviews WHERE decision IS NOT NULL ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        self::assertCount(3, $this->access->runs()[0]['decisions']);
        $this->db->query("UPDATE rules SET display_name='edited' WHERE verdict='gray'");
        $this->access->change(['action' => 'disable_run', 'id' => $run['run_id']]);
        self::assertSame(['gray'], $this->db->query('SELECT verdict FROM rules WHERE enabled=1')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testHistorySurvivesEditsAndCommentsKeepRunOwnership(): void
    {
        $this->writable();
        $batch = $this->call('reserve_triage_batch', ['account_id' => 1]);
        $run = $batch['run_id'];
        $this->call('submit_triage_batch', ['account_id' => 1, 'run_id' => $run, 'decisions' => [
            (object) ['message' => $batch['items'][0]['message'], 'verdict' => 'black', 'pattern' => 'a@a.test', 'reason' => 'Spam'],
            (object) ['message' => $batch['items'][1]['message'], 'reason' => 'Unknown'],
        ]]);
        $manager = new ImapCleaner\Storage\RuleManager($this->db, 1);
        $list = $manager->listing();
        $rule = $list['items'][0];
        $id = $rule['id'];
        $history = $manager->history($id);
        self::assertSame(['Spam'], array_column($history, 'reason'));
        self::assertSame('Client', $history[0]['client']);
        self::assertSame(['Spam','Unknown'], array_column($manager->history($id, $run), 'reason'));
        self::assertSame([], $manager->history($id, $run + 1));
        self::assertSame([], (new ImapCleaner\Storage\RuleManager($this->db, 2))->history($id, $run));
        $manager->change(['action' => 'edit', 'revision' => $list['revision'], 'comment' => 'My note'] + $rule);
        $this->access->change(['action' => 'disable_run', 'id' => $run]);
        $list = $manager->listing();
        self::assertSame(0, $list['items'][0]['enabled']);
        self::assertSame('My note', $list['items'][0]['comment']);
        $manager->change(['action' => 'edit', 'revision' => $list['revision'], 'value' => 'different@a.test'] + $list['items'][0]);
        self::assertSame('a@a.test', $manager->history($id)[0]['pattern']);
        self::assertSame('Spam', $manager->history($id)[0]['reason']);
    }

    public function testExpiryManualAndConflict(): void
    {
        $this->writable();
        $a = ['account_id' => 1];
        $batch = $this->call('reserve_triage_batch', $a);
        $args = $a + ['run_id' => $batch['run_id'], 'message' => $batch['items'][0]['message'], 'reason' => 'Unclear'];
        $this->db->query("INSERT INTO rules(account_id,verdict,scope,value) VALUES(1,'white','domain','a.test')");
        self::assertTrue($this->call('create_rule', $args + ['verdict' => 'black', 'pattern' => 'a@a.test'])['result']['isError']);
        self::assertTrue($this->call('create_rule', $args + ['verdict' => 'black', 'pattern' => 'x@z.test'])['result']['isError']);
        self::assertSame(1, $this->call('mark_for_manual_triage', $args)['manual']);
        $this->db->query("UPDATE mcp_runs SET expires_at='2001-01-01'");
        $args['message'] = $batch['items'][1]['message'];
        self::assertTrue($this->call('mark_for_manual_triage', $args)['result']['isError']);
        self::assertSame(2, $this->call('get_triage_stats', $a)['states']['needs-triage']);
        self::assertSame('Unclear', (new ReviewTriage($this->db, 1, false))->entries()[1]['reason']);
        self::assertCount(2, $this->call('reserve_triage_batch', $a)['items']);
        $this->access->change(['action' => 'revoke', 'id' => 1]);
        self::assertSame(2, (new ReviewTriage($this->db, 1, false))->counts(3)['needs-triage']);
    }

    public function testBroadWildcardRequiresBothPermissionAndConfirmation(): void
    {
        $this->access->change(['action' => 'toggle', 'enabled' => true]);
        $this->access->change(['action' => 'create', 'accounts' => [1], 'name' => 'Broad',
            'permissions' => [1 => ['gray:wildcard','gray:broad','black:wildcard']]]);
        $batch = $this->call('reserve_triage_batch', ['account_id' => 1]);
        $args = ['account_id' => 1, 'run_id' => $batch['run_id'], 'message' => $batch['items'][0]['message'],
            'pattern' => '*.test', 'reason' => 'Fixture'];
        self::assertTrue($this->call('create_rule', $args + ['verdict' => 'gray'])['result']['isError']);
        self::assertTrue($this->call('create_rule', $args + ['verdict' => 'black','confirm_broad' => true])['result']['isError']);
        self::assertSame(3, $this->call('create_rule', $args + ['verdict' => 'gray','confirm_broad' => true])['matched']);
    }

    public function testSimulation(): void
    {
        $this->writable();
        $this->db->query("UPDATE account_settings SET mode='dry' WHERE account_id=1");
        $dry = new ImapCleaner\Storage\DryReviews($this->db, 1);
        $items = [];
        foreach ([1 => 'a@a.test', 2 => 'b@a.test', 3 => 'c@c.test'] as $uid => $sender) {
            $this->db->query("INSERT INTO scan_cache(account_id,folder,validity,uid,sender) VALUES(1,'INBOX',42,?,?)", [$uid,$sender]);
        }
        $dry->publish('abc', 42, $dry->rulesHash(), [1,2,3]);
        $context = $dry->context($dry->snapshot());
        $items[] = ['available' => true, 'message' => $context.':1', 'sender' => 'a@a.test'];
        $batch = $this->db->transaction(fn () => (new ImapCleaner\Mcp\Triage($this->db, 1, 1))->reserve(['items' => $items, 'next' => null]));
        $result = $this->call('create_rule', ['account_id' => 1, 'run_id' => $batch['run_id'], 'message' => $context.':1',
            'pattern' => 'a.test', 'verdict' => 'gray', 'reason' => 'Newsletter']);
        self::assertSame(2, $result['matched']);
        self::assertSame(1, $dry->snapshot()['total']);
        self::assertSame($dry->rulesHash(), $dry->snapshot()['rules_hash']);
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM actions')->fetchColumn());
    }

    public function testEditKeepsSecretAndRefreshesToolsAndChecks(): void
    {
        $secret = $this->grant([1]);
        $this->access->change(['action' => 'toggle', 'enabled' => true]);
        $tools = fn () => array_column($this->rpc('tools/list')['result']['tools'], 'name');
        $edit = function (array $permissions) {
            $key = $this->access->settings()['keys'][0];
            $result = $this->access->change(['action' => 'edit', 'name' => 'Updated', 'id' => $key['id'],
                'revision' => $key['revision'], 'accounts' => array_keys($permissions), 'permissions' => $permissions]);
            self::assertSame([], $result);
        };
        $a = ['account_id' => 1];
        self::assertCount(9, $tools());
        $edit([1 => ['manual']]);
        self::assertContains('mark_for_manual_triage', $tools());
        self::assertNotContains('create_rule', $tools());
        $batch = $this->call('reserve_triage_batch', $a);
        $args = $a + ['run_id' => $batch['run_id'], 'message' => $batch['items'][0]['message'], 'reason' => 'Test'];
        $edit([1 => ['gray:sender']]);
        self::assertContains('create_rule', $tools());
        self::assertNotContains('mark_for_manual_triage', $tools());
        self::assertTrue($this->call('mark_for_manual_triage', $args)['result']['isError']);
        self::assertSame(3, $this->call('get_triage_stats', $a)['states']['in-triage']);
        $edit([1 => ['gray:sender'], 2 => ['manual']]);
        self::assertCount(15, $tools());
        self::assertTrue($this->call('mark_for_manual_triage', $args)['result']['isError']);
        $edit([1 => [], 2 => []]);
        self::assertCount(9, $tools());
        self::assertSame(0, $this->call('get_triage_stats', $a)['states']['in-triage']);
        self::assertTrue($this->call('reserve_triage_batch', $a)['result']['isError']);
        $edit([2 => ['manual']]);
        self::assertSame(1, $this->access->authenticate('Bearer '.$secret));
        self::assertSame('Updated', $this->access->settings()['keys'][0]['name']);
        self::assertTrue($this->call('get_triage_stats', $a)['result']['isError']);
        $this->db->query("UPDATE account_settings SET mode='paused' WHERE account_id=2");
        self::assertSame(['list_accounts'], $tools());
    }

    public function testStaleAndInvalidEditsDoNotOverwriteGrants(): void
    {
        $this->writable();
        $original = $this->access->settings()['keys'][0];
        $edit = ['action' => 'edit', 'id' => 1, 'name' => 'Updated', 'accounts' => [2], 'revision' => $original['revision']];
        try {
            $this->access->change($edit + ['permissions' => [2 => ['white:broad']]]);
            self::fail('Invalid wildcard permission accepted');
        } catch (InvalidArgumentException) {
            self::assertSame($original, $this->access->settings()['keys'][0]);
        }
        $this->access->change($edit);
        $this->expectException(LogicException::class);
        $this->access->change($edit);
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
        self::assertCount(9, $this->rpc('tools/list')['result']['tools']);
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
