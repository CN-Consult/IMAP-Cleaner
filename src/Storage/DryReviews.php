<?php

namespace ImapCleaner\Storage;

use ImapCleaner\Classification\RuleMatcher;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Decision\Decision;
use ImapCleaner\Imap\ImapFailure;
use ImapCleaner\Imap\ImapServer;
use ImapCleaner\Mail\HeaderParser;
use ImapCleaner\Mail\MailAddress;
use ImapCleaner\Mail\MailParseException;
use ImapCleaner\Mail\TextPreview;
use LogicException;

/** An inbox UID is never a review ID. Simulation decisions can only learn rules. */
final readonly class DryReviews
{
    private const ROWS = ' FROM dry_reviews d JOIN account_settings a ON a.account_id=d.account_id
        JOIN json_each(d.uids) u CROSS JOIN scan_cache c ON c.account_id=d.account_id AND c.folder=a.mailbox
        AND c.validity=d.validity AND c.uid=u.value
        WHERE d.account_id=? AND a.revision=d.settings_revision AND a.mode=\'dry\'';

    public function __construct(private SqliteStore $db, private int $account)
    {
    }

    public function rulesHash(): string
    {
        $rules = $this->db->query(
            'SELECT verdict,scope,value FROM rules WHERE account_id=? AND enabled=1 ORDER BY id',
            [$this->account]
        )->fetchAll();
        return hash('sha256', serialize($rules));
    }

    public function publish(string $settings, int $validity, string $hash, array $uids): bool
    {
        return $this->db->transaction(function () use ($settings, $validity, $hash, $uids) {
            // A rule learned while this scan was running must not be undone by stale results.
            if ($hash !== $this->rulesHash() || !$this->db->query(
                "SELECT 1 FROM account_settings WHERE account_id=? AND revision=? AND mode='dry'",
                [$this->account, $settings]
            )->fetchColumn()) {
                return false;
            }
            // A one-time choice made while this scan was running must not reopen the case.
            $decided = $this->db->query(
                'SELECT uid FROM scan_cache c JOIN account_settings a ON a.account_id=c.account_id AND a.mailbox=c.folder
                 WHERE c.account_id=? AND c.validity=? AND c.once_verdict IS NOT NULL',
                [$this->account, $validity]
            )->fetchAll(\PDO::FETCH_COLUMN);
            $this->store($settings, $validity, $hash, array_diff($uids, $decided));
            return true;
        });
    }

    private function store(string $settings, int $validity, string $hash, array $uids): void
    {
        // IMAP search results and local rule decisions may enumerate the same set differently.
        rsort($uids, SORT_NUMERIC);
        $ids = json_encode($uids, JSON_THROW_ON_ERROR);
        $revision = 'dry-'.hash('sha256', serialize([$this->account, $settings, $validity, $hash, $ids]));
        $this->db->query(
            'INSERT INTO dry_reviews(account_id,settings_revision,validity,rules_hash,revision,uids,total) VALUES(?,?,?,?,?,?,?)
             ON CONFLICT(account_id) DO UPDATE SET settings_revision=excluded.settings_revision,validity=excluded.validity,
             rules_hash=excluded.rules_hash,revision=excluded.revision,uids=excluded.uids,total=excluded.total
             WHERE dry_reviews.revision!=excluded.revision',
            [$this->account, $settings, $validity, $hash, $revision, $ids, count($uids)]
        );
    }

    /** Inside the same write transaction as the matching rule inserts. */
    public function removeMatches(array $scan, array $ids): void
    {
        $uids = $this->db->query('SELECT uids FROM dry_reviews WHERE account_id=? AND revision=?', [$this->account, $scan['revision']])->fetchColumn();
        $remaining = array_diff(json_decode($uids, true, flags: JSON_THROW_ON_ERROR), $ids);
        $this->store($scan['settings_revision'], $scan['validity'], $this->rulesHash(), $remaining);
    }

    public function snapshot(): ?array
    {
        return $this->db->query(
            "SELECT d.revision,d.total,d.settings_revision,d.validity,d.rules_hash FROM dry_reviews d
             JOIN account_settings a ON a.account_id=d.account_id AND a.revision=d.settings_revision
             WHERE d.account_id=? AND a.mode='dry'",
            [$this->account]
        )->fetch() ?: null;
    }

    /** Keep repeated senders compact even for large inboxes. */
    public function groups(string $revision): array
    {
        $rows = $this->db->query(
            'SELECT c.sender, json_group_array(c.uid) AS ids'.self::ROWS.'
             AND d.revision=? GROUP BY c.sender ORDER BY max(c.uid) DESC',
            [$this->account, $revision]
        );
        $groups = [];
        foreach ($rows as $row) {
            $groups[] = [$row['sender'], json_decode($row['ids'], true, flags: JSON_THROW_ON_ERROR)];
        }
        return $groups;
    }

    public function context(array $scan): string
    {
        return 'dry-'.hash('sha256', serialize([$this->account, $scan['settings_revision'], $scan['validity']]));
    }

    public function currentMessage(int $uid, string $context): array
    {
        return $this->message($uid, '', $context);
    }

    private function message(int $uid, string $revision, ?string $context): array
    {
        $row = $this->db->query(
            'SELECT d.revision,d.settings_revision,d.validity,d.rules_hash,c.sender,a.mailbox'.self::ROWS.' AND c.uid=?',
            [$this->account, $uid]
        )->fetch();
        if (!$row) {
            throw new LogicException('This message is no longer in the simulation.');
        }
        if ($context !== null ? $this->context($row) !== $context : $row['revision'] !== $revision) {
            throw new LogicException('Mailbox or simulation changed. Refresh the queue.');
        }
        if ($row['rules_hash'] !== $this->rulesHash()) {
            throw new LogicException('Simulation changed. Refresh after the next scan.');
        }
        return $row;
    }

    public function detail(int $uid, string $revision, ?string $context = null): array
    {
        $row = $this->message($uid, $revision, $context);
        [$config, , $dry] = (new AccountSettings($this->db))->configuration($this->account, $row['settings_revision']);
        if (!$dry) {
            throw new LogicException('Account mode changed.');
        }
        $server = new ImapServer($config->server, $config->imapPort, $config->emailAddress, $config->password);
        $client = $server->open($config->mailbox, true);
        try {
            $available = $client->uidValidity === $row['validity'] && $client->isUnread($uid);
            if ($available) {
                $header = $client->readHeader($uid);
                $part = $client->readPreview($uid);
            }
        } catch (\Throwable $e) {
            throw ImapFailure::diagnose($e->getMessage(), 'preview');
        } finally {
            $client->disconnect();
        }
        if (!$available) {
            throw new LogicException('Message was read, moved or removed. The next scan will update the queue.', 410);
        }
        return self::preview($row['sender'], $header, $part);
    }

    public static function preview(?string $sender, string $header, array $part): array
    {
        try {
            $mail = (new HeaderParser())->parse($header);
        } catch (MailParseException $error) {
            $mail = null;
        }
        if ($mail?->sender->value !== $sender) {
            throw new LogicException('Sender changed.');
        }
        return ReviewRepository::patterns($sender) + [
            'preview' => TextPreview::extract($header, $part['body']),
            'sender_issue' => $error->issue ?? null,
            'subject' => $mail?->subject ?? $error->subject ?? '', 'display_name' => $mail?->displayName,
            'received_at' => $part['receivedAt'] ?? $mail?->date->format(DATE_ATOM),
        ];
    }

    /** The caller validates queue membership and removes matches in the same transaction. */
    public function saveSingle(int $uid, int $validity, Verdict $verdict, ?int $run = null): void
    {
        $key = [$this->account, $validity, $uid];
        if (!$this->db->query(
            "UPDATE scan_cache SET once_verdict=?,once_run=? WHERE account_id=? AND validity=? AND uid=? AND once_verdict IS NULL
             AND folder=(SELECT mailbox FROM account_settings WHERE account_id=scan_cache.account_id AND mode='dry')",
            [$verdict->value, $run, ...$key]
        )->rowCount()) {
            throw new LogicException('Simulation changed.');
        }
        $this->db->query(
            'DELETE FROM review_triage WHERE account_id=? AND validity=? AND uid=?
             AND folder=(SELECT mailbox FROM account_settings WHERE account_id=review_triage.account_id)',
            $key
        );
    }

    public function decide(int $uid, string $revision, string $choice, ?ReviewImpact $impact = null): int
    {
        return $this->db->transaction(function () use ($uid, $revision, $choice, $impact) {
            $row = $this->message($uid, $revision, $impact?->context);
            if ($single = Decision::single($choice)) {
                $impact?->check([$uid]);
                $this->saveSingle($uid, $row['validity'], $single);
                $this->removeMatches($row, [$uid]);
                return 1;
            }
            $options = $row['sender'] ? Decision::options(new MailAddress($row['sender'])) : [];
            $rule = $options[$choice]->newRule ?? throw new LogicException('Choose a permanent rule.');
            $matcher = new RuleMatcher();
            $matcher->add($rule);
            $remaining = [];
            $matched = [];
            foreach ($this->groups($row['revision']) as [$sender, $ids]) {
                if ($sender && $matcher->match(new MailAddress($sender))) {
                    array_push($matched, ...$ids);
                } else {
                    array_push($remaining, ...$ids);
                }
            }
            $impact?->check($matched);
            (new SqliteRuleRepository($this->db, $this->account))->learn($rule, '', 'web');
            $this->store($row['settings_revision'], $row['validity'], $this->rulesHash(), $remaining);
            return count($matched);
        });
    }
}
