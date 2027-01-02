<?php

namespace ImapCleaner\Worker;

use ImapCleaner\Imap\ImapClient;
use ImapCleaner\Imap\MailServer;
use ImapCleaner\Mail\HeaderParser;
use ImapCleaner\Mail\TextPreview;
use ImapCleaner\Mail\MailParseException;
use ImapCleaner\Storage\MessageRepository;
use ImapCleaner\Storage\ReviewRepository;
use ImapCleaner\Storage\SqliteStore;
use RuntimeException;

final readonly class ReviewProcessor
{
    public ReviewRepository $reviews;

    public function __construct(
        private SqliteStore $db,
        private int $account,
        private AccountConfiguration $config,
        private MailServer $server,
        private ?StatusTracker $status = null,
        private ?Shutdown $shutdown = null,
        private ?\Closure $log = null
    ) {
        $this->reviews = new ReviewRepository($db, $account);
        $folders = [$config->mailbox, $config->probablySpamTargetFolder, $config->spamTargetFolder, $config->graylistTargetFolder];
        if (in_array('', $folders, true) || count(array_unique(array_map('strtolower', $folders))) !== 4) {
            throw new RuntimeException('Use distinct inbox, review, spam and graylist folders');
        }
    }

    /** Yield to the inbox between batches. CLI review:process still drains the folder. */
    public function processBatch(): int
    {
        return $this->process(500, 200);
    }

    /** Serialize the IMAP side effects across CLI and worker. The OS releases the lock on exit. */
    public function process(int $readLimit = PHP_INT_MAX, int $moveLimit = PHP_INT_MAX): int
    {
        $lock = fopen(SqliteStore::path().'-reviews-'.$this->account, 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Review processing already active or lock unavailable');
        }
        try {
            $this->status?->updateStatus('processing reviews');
            $folder = $this->config->probablySpamTargetFolder;
            $client = $this->server->open($folder);
            try {
                $this->status?->connected();
                if (!$client->uidValidity) {
                    throw new RuntimeException('Missing quarantine UIDVALIDITY');
                }
                $active = array_fill_keys($client->activeUids(), true);
                $this->discover($client, $folder, $client->uidValidity, $active, $readLimit);
                if ($this->shutdown?->requested) {
                    return 0;
                }
                // Only discovery is sliced. Reconciliation needs every active UID.
                $this->status?->reviewStage('rules');
                $this->reviews->reconcile(
                    $folder,
                    $client->uidValidity,
                    $active,
                    fn (int $done, int $total) => $this->status?->reviewStage('rules', $done, $total)
                );
                return $this->execute($client, $folder, $active, $moveLimit);
            } finally {
                $client->disconnect();
            }
        } finally {
            fclose($lock);
        }
    }

    /** Read actual destination UIDs, including moves completed just before a crash. */
    private function discover(ImapClient $client, string $folder, int $validity, array $active, int $limit): void
    {
        $known = $this->db->query(
            'SELECT m.uid FROM messages m JOIN reviews r ON r.message_id=m.id
             WHERE m.account_id=? AND m.folder=? AND m.uid_validity=? AND (r.decision IS NOT NULL OR (r.preview IS NOT NULL AND (m.sender IS NOT NULL OR r.sender_issue IS NOT NULL)))',
            [$this->account, $folder, $validity]
        )->fetchAll(\PDO::FETCH_COLUMN);
        $messages = new MessageRepository($this->db, $this->account);
        $parser = new HeaderParser();
        $missing = array_diff_key($active, array_flip($known));
        $total = count($active);
        $done = $total - count($missing);
        $this->status?->reviewStage('sync', $done, $total);
        // Prefer recent arrivals while making room for the older backlog.
        $batch = array_slice($missing, -$limit, null, true);
        if ($batch && $this->log) {
            ($this->log)("Quarantine sync starting at $done/$total, batch size ".count($batch));
        }
        foreach ($batch as $uid => $_) {
            if ($this->shutdown?->requested) {
                break;
            }
            $this->status?->heartbeat();
            $header = $client->readHeader($uid);
            $part = $client->readPreview($uid);
            $preview = TextPreview::extract($header, $part['body']);
            $receivedAt = $part['receivedAt'];
            $issue = null;
            try {
                $mail = $parser->parse($header);
            } catch (MailParseException $issue) {
                $mail = null;
            }
            $this->db->transaction(function () use ($messages, $folder, $validity, $uid, $mail, $preview, $receivedAt, $issue) {
                $this->reviews->open($messages->remember($folder, $validity, $uid, $mail), $preview, $receivedAt, $issue);
            });
            ++$done;
            $this->status?->reviewStage('sync', $done, $total);
        }
        if ($batch && $this->log) {
            ($this->log)("Quarantine sync $done/$total, ".($total - $done).' remaining');
        }
    }

    private function execute(ImapClient $client, string $folder, array $active, int $limit): int
    {
        $count = 0;
        $failure = null;
        $actions = $this->reviews->pendingActions($limit);
        $total = count($actions);
        if ($total === 0) {
            return 0;
        }
        $this->status?->reviewStage('moves', 0, $total);
        foreach ($actions as $index => $action) {
            if ($this->shutdown?->requested) {
                break;
            }
            $this->status?->heartbeat();
            $id = $action['id'];
            $uid = $action['uid'];
            if ($action['folder'] !== $folder || $action['uid_validity'] !== $client->uidValidity || !isset($active[$uid])) {
                $this->reviews->actionState($id, 'done', 'missing');
                $this->status?->reviewStage('moves', $index + 1, $total);
                continue;
            }
            $target = match (explode(':', $action['decision'])[0]) {
                'allow', 'white' => $this->config->mailbox,
                'black', 'spam' => $this->config->spamTargetFolder,
                'gray' => $this->config->graylistTargetFolder,
            };
            $this->reviews->actionState($id, 'running');
            try {
                $moved = $client->moveReviewed($uid, $target, $action['decision'] === 'allow:once');
                $this->reviews->actionState($id, 'done', $moved ? 'moved' : 'missing', $target);
                $count += (int) $moved;
            } catch (\Exception $e) {
                $this->reviews->actionState($id, 'failed', null, $target);
                if ($failure) {
                    error_log(FailureLog::format("Additional quarantine action failure uid=$uid", $e));
                }
                $failure ??= $e;
                if ($e instanceof \DirectoryTree\ImapEngine\Exceptions\ImapConnectionException || ($e instanceof \ImapCleaner\Imap\ImapFailure && $e->connection)) {
                    break;
                }
            }
            $this->status?->reviewStage('moves', $index + 1, $total);
        }
        if ($this->log) {
            ($this->log)("Quarantine moves: $count moved out of $total scheduled in this batch");
        }
        if ($failure) {
            throw $failure;
        }
        return $count;
    }
}
