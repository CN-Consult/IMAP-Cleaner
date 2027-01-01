<?php

use ImapCleaner\Classification\Campaigns;
use ImapCleaner\Classification\Classifier;
use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\RuleMatcher;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Mail\MailAddress;
use ImapCleaner\Storage\SqliteStore;
use PHPUnit\Framework\TestCase;

final class GlobTest extends TestCase
{
    public function testComponentsAndPriority(): void
    {
        $matcher = new RuleMatcher();
        foreach (['news@*.digital', 'from@*.top', '*-gurus.de', 'promo?@sale-*.shop', 'newsletter-*@example.com'] as $mask) {
            $matcher->add(Rule::pattern(Verdict::Spam, $mask));
        }
        foreach (['news@foo.DIGITAL', 'from@eyersoct.top', 'user@finance-gurus.de', 'promo1@sale-abc.shop', 'newsletter-@example.com'] as $sender) {
            self::assertNotNull($matcher->match(new MailAddress($sender)), $sender);
        }
        foreach (['News@abc.digital', 'news@a.b.digital', 'news@digital', 'support@foo.digital', 'user@abc.finance-gurus.de',
            'news@foo.digital.test', 'promo11@sale-abc.shop', 'promo@sale-abc.shop', 'from@a.top.example'] as $sender) {
            self::assertNull($matcher->match(new MailAddress($sender)), $sender);
        }
        $sender = new MailAddress('news@one.digital');
        $classifier = new Classifier([
            Rule::pattern(Verdict::Spam, 'news@one.digital'),
            Rule::pattern(Verdict::Gray, 'news@*.digital'),
            Rule::pattern(Verdict::Allow, 'n*@*.digital'),
            Rule::pattern(Verdict::Allow, 'news@o*.digital'),
        ]);
        self::assertSame('news@o*.digital', $classifier->match($sender)->value);
        self::assertTrue(Rule::pattern(Verdict::Spam, '?*.com')->isBroad());
        self::assertFalse(Rule::pattern(Verdict::Spam, 'news@*.digital')->isBroad());
    }

    public function testRejectAmbiguousOrUnboundedPatterns(): void
    {
        foreach (['*.test', '*@*.test', 'foo.bar', '*..test', 'foo@abc.??', 'bad**.test', 'x*@foo@bar.test', 'a/@*.test'] as $raw) {
            try {
                Rule::glob(Verdict::Spam, $raw);
                self::fail('Accepted '.$raw);
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testCampaignShapes(): void
    {
        $counts = [];
        foreach (['art','music','craft'] as $i => $name) {
            $counts['news@'.$name.'-gurus.de'] = 1;
            $counts['from@'.$name.'.top'] = 2;
            $counts['notice'.$i.'@provider.test'] = 1;
            $counts['user@'.$name.'.demo.test'] = 1;
        }
        $found = array_column(Campaigns::find($counts), null, 'pattern');
        foreach (['*-gurus.de','from@*.top','notice*@provider.test','*.demo.test'] as $pattern) {
            self::assertArrayHasKey($pattern, $found);
        }
        self::assertSame(6, $found['from@*.top']['messages']);
        self::assertArrayNotHasKey('*.top', $found);
    }

    public function testConflictBoundaries(): void
    {
        $glob = Rule::glob(Verdict::Spam, 'news*@a*.digital')->glob;
        foreach (['news@example.digital' => false, 'news@abc.digital' => true, 'n?s*@*x.digital' => false,
            'n?ws@*x.digital' => true, '*.digital' => true, '*.abc.digital' => false, 'abc.digital' => true,
            '*-shop.digital' => true, 'news@sub.abc.digital' => false] as $mask => $expected) {
            self::assertSame($expected, $glob->overlaps(Rule::pattern(Verdict::Allow, $mask)), $mask);
        }
    }

    public function testIndexAtMailboxScale(): void
    {
        $start = microtime(true);
        $matcher = new RuleMatcher();
        for ($i = 0; $i < 5000; ++$i) {
            $matcher->add(Rule::glob(Verdict::Spam, "news$i@*.digital"));
            $matcher->add(Rule::glob(Verdict::Spam, "*-campaign$i.de"));
        }
        $matches = 0;
        for ($i = 0; $i < 25000; ++$i) {
            $matches += (int) (bool) $matcher->match(new MailAddress("news$i@host.digital"));
            $matches += (int) (bool) $matcher->match(new MailAddress("sender@host-campaign$i.de"));
        }
        self::assertSame(10000, $matches);
        if (getenv('SCAN_TIMINGS')) {
            fwrite(STDERR, sprintf("10k globs, 50k matches %.3fs\n", microtime(true) - $start));
        }
    }

    public function testMigrationPreservesOwnershipAndDetachedHistory(): void
    {
        $path = tempnam('/tmp', 'beta16');
        try {
            $old = new PDO('sqlite:'.$path);
            $old->exec('PRAGMA foreign_keys=ON');
            foreach (glob(__DIR__.'/../resources/migrations/*.sql') as $file) {
                if ((int) basename($file) <= 13) {
                    $old->exec(file_get_contents($file));
                }
            }
            $old->exec("PRAGMA application_id=0x494D4150; PRAGMA user_version=13;
                INSERT INTO accounts VALUES(1,'server',993,'user','Test',NULL);
                INSERT INTO rules(id,account_id,verdict,scope,value,comment,hits) VALUES(9,1,'black','domain','a.test','Note',77);
                INSERT INTO rule_sources VALUES(9,'mcp:1');
                INSERT INTO mcp_runs(id,account_id,key_id,client,mode,reserved) VALUES(1,1,1,'Client','active',2);
                INSERT INTO mcp_decisions(run_id,message,reason,rule_id,original_rule_id) VALUES(1,'1','One',9,9),(1,'2','Two',NULL,9)");
            $old = null;
            $db = SqliteStore::open($path);
            self::assertSame([], $db->query('PRAGMA foreign_key_check')->fetchAll());
            self::assertSame('mcp:1', $db->query('SELECT source FROM rule_sources WHERE rule_id=9')->fetchColumn());
            self::assertSame([9,null], $db->query('SELECT rule_id FROM mcp_decisions ORDER BY message')->fetchAll(PDO::FETCH_COLUMN));
            self::assertSame(77, $db->query("SELECT hits FROM rules WHERE comment='Note'")->fetchColumn());
            $db->query('UPDATE rules SET enabled=0 WHERE id=9');
            self::assertSame(0, $db->query('SELECT count(rule_id) FROM mcp_decisions')->fetchColumn());
            self::assertSame(2, $db->query('SELECT count(*) FROM mcp_decisions WHERE original_rule_id=9')->fetchColumn());
        } finally {
            unlink($path);
        }
    }
}
