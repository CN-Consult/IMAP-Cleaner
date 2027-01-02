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
        private ?Shutdown $shutdown = null
    ) {
        $this->reviews = new ReviewRepository($db, $account);
        $folders = [$config->mailbox, $config->probablySpamTargetFolder, $config->spamTargetFolder, $config->graylistTargetFolder];
        if (in_array('', $folders, true) || count(array_unique(array_map('strtolower', $folders))) !== 4) {
            throw new RuntimeException('Use distinct inbox, review, spam and graylist folders');
        }
    }

    /** Serialize the IMAP side effects across CLI and worker. The OS releases the lock on exit. */
    public function process(): int
    {
        $lock = fopen(SqliteStore::path().'-reviews-'.$this->account, 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Review processing already active or lock unavailable');
        }
        try {
            $folder = $this->config->probablySpamTargetFolder;
            $client = $this->server->open($folder);
            try {
                $this->status?->connected();
                if (!$client->uidValidity) {
                    throw new RuntimeException('Missing quarantine UIDVALIDITY');
                }
                $active = array_fill_keys($client->activeUids(), true);
                $this->discover($client, $folder, $client->uidValidity, $active);
                $this->reviews->reconcile($folder, $client->uidValidity, $active);
                return $this->execute($client, $folder, $active);
            } finally {
                $client->disconnect();
            }
        } finally {
            fclose($lock);
        }
    }

    /** Read actual destination UIDs, including moves completed just before a crash. */
    private function discover(ImapClient $client, string $folder, int $validity, array $active): void
    {
        $known = $this->db->query(
            'SELECT m.uid FROM messages m JOIN reviews r ON r.message_id=m.id
             WHERE m.account_id=? AND m.folder=? AND m.uid_validity=? AND (r.decision IS NOT NULL OR (r.preview IS NOT NULL AND (m.sender IS NOT NULL OR r.sender_issue IS NOT NULL)))',
            [$this->account, $folder, $validity]
        )->fetchAll(\PDO::FETCH_COLUMN);
        $messages = new MessageRepository($this->db, $this->account);
        $parser = new HeaderParser();
        foreach (array_diff_key($active, array_flip($known)) as $uid => $_) {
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
        }
    }

    private function execute(ImapClient $client, string $folder, array $active): int
    {
        $count = 0;
        $failure = null;
        foreach ($this->reviews->pendingActions() as $action) {
            if ($this->shutdown?->requested) {
                break;
            }
            $this->status?->heartbeat();
            $id = $action['id'];
            $uid = $action['uid'];
            if ($action['folder'] !== $folder || $action['uid_validity'] !== $client->uidValidity || !isset($active[$uid])) {
                $this->reviews->actionState($id, 'done', 'missing');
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
        }
        if ($failure) {
            throw $failure;
        }
        return $count;
    }
}
