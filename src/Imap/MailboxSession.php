<?php

namespace ImapCleaner\Imap;

use DirectoryTree\ImapEngine\Connection\ImapConnection;
use DirectoryTree\ImapEngine\Connection\Streams\ImapStream;
use DirectoryTree\ImapEngine\Support\Str;
use RuntimeException;

/** UID operations on one selected folder. Never send CLOSE or unscoped EXPUNGE. */
final class MailboxSession extends ImapConnection implements ImapClient
{
    public private(set) ?int $uidValidity = null;
    private ?int $next = null;
    private array $extensions;
    private string $folder;
    private bool $readOnly;

    public static function open(string $server, int $port, string $user, #[\SensitiveParameter] string $password, string $folder, bool $readOnly = false): self
    {
        $stream = new ImapStream();
        $session = new self($stream);
        $session->folder = $folder;
        $session->readOnly = $readOnly;
        $stage = 'connect';
        error_clear_last();
        try {
            $session->connect($server, $port, ['encryption' => 'ssl', 'timeout' => 6]);
            $stream->setTimeout(6);
            $stage = 'login';
            $session->login($user, $password);
            $stage = 'capability';
            $session->extensions = array_map(static fn ($token) => strtoupper($token->value), $session->capability()->tokensAfter(2));
            $stage = 'select';
            $responses = $readOnly ? $session->examine($folder) : $session->select($folder);
            foreach ($responses as $line) {
                if (preg_match('/\[UIDNEXT (\d+)\]/i', (string) $line, $match)) {
                    $session->next = (int) $match[1];
                }
                if (preg_match('/\[UIDVALIDITY (\d+)\]/i', (string) $line, $match)) {
                    $session->uidValidity = (int) $match[1];
                }
            }
            return $session;
        } catch (\Throwable $e) {
            $detail = $e->getMessage();
            if ($stage === 'connect') {
                $detail .= ' '.(error_get_last()['message'] ?? '');
            }
            $session->disconnect();
            if (!$e instanceof \Exception) {
                throw $e;
            }
            throw ImapFailure::diagnose($detail, $stage, $e instanceof \DirectoryTree\ImapEngine\Exceptions\ImapConnectionException);
        }
    }

    public function isUnread(int $uid): bool
    {
        return $this->findUids(['UID', (string) $uid, 'UNSEEN', 'UNDELETED']) === [$uid];
    }

    public function nextUid(): int
    {
        return $this->next ?: throw new RuntimeException('Missing UIDNEXT');
    }

    public function unreadUids(?string $since = null, ?int $minimumUid = null): array
    {
        $criteria = ['UNSEEN', 'UNDELETED'];
        if ($since !== null) {
            array_push($criteria, 'SINCE', $since);
        }
        if ($minimumUid !== null) {
            array_push($criteria, 'UID', $minimumUid.':*');
        }
        $uids = $this->findUids($criteria);
        // IMAP ranges are bidirectional. N:* may include the last old UID.
        return $minimumUid === null ? $uids : array_values(array_filter($uids, static fn ($uid) => $uid >= $minimumUid));
    }

    public function activeUids(): array
    {
        return $this->findUids(['UNDELETED']);
    }

    public function before(string $date): array
    {
        return $this->findUids(['UNDELETED', 'BEFORE', $date]);
    }

    private function findUids(array $criteria): array
    {
        return array_map(static fn ($token) => (int) $token->value, $this->search($criteria)->tokensAfter(2));
    }

    public function readPreview(int $uid): array
    {
        return $this->previewParts([$uid])[$uid] ?? throw new RuntimeException("Missing preview for UID $uid");
    }

    /** Fetch a bounded batch with one search and two PEEK fetches on an examined folder. */
    public function unreadPreviews(array $uids): array
    {
        if (!$this->readOnly || !$uids || count($uids) > 50) {
            throw new \LogicException('Expected 1–50 messages in a read-only mailbox.');
        }
        $unread = array_values(array_intersect($uids, $this->findUids(['UID', Str::set($uids), 'UNSEEN', 'UNDELETED'])));
        if (!$unread) {
            return [];
        }
        $headers = $this->readHeaders($unread);
        $results = [];
        foreach ($this->previewParts($unread) as $uid => $part) {
            if (isset($headers[$uid])) {
                $results[$uid] = ['header' => $headers[$uid]] + $part;
            }
        }
        return $results;
    }

    private function previewParts(array $uids): array
    {
        $parts = [];
        foreach ($this->fetch(['INTERNALDATE', 'BODY.PEEK[TEXT]<0.8192>'], $uids) as $response) {
            $fields = $response->tokenAt(3);
            if (!$fields instanceof \DirectoryTree\ImapEngine\Connection\Responses\Data\ListData) {
                continue;
            }
            $uid = (int) $fields->lookup('UID')?->value;
            if (in_array($uid, $uids, true) && $fields->lookup('INTERNALDATE')) {
                $date = \DateTimeImmutable::createFromFormat('j-M-Y H:i:s O', trim($fields->lookup('INTERNALDATE')?->value ?? ''));
                $parts[$uid] = [
                    'body' => (string) ($fields->lookup('<0>')?->value ?? ''),
                    'receivedAt' => $date ? $date->format(DATE_ATOM) : null,
                ];
            }
        }
        return $parts;
    }

    public function readHeader(int $uid): string
    {
        return $this->readHeaders([$uid])[$uid] ?? throw new RuntimeException("Missing header for UID $uid");
    }

    public function readHeaders(array $uids): array
    {
        $headers = [];
        if (!$uids) {
            return [];
        }
        foreach ($this->bodyHeader($uids, true) as $response) {
            $fields = $response->tokenAt(3);
            if (!$fields instanceof \DirectoryTree\ImapEngine\Connection\Responses\Data\ListData) {
                continue;
            }
            $uid = (int) $fields->lookup('UID')?->value;
            $header = $fields->lookup('[HEADER]')?->value;
            if (is_string($header) && in_array($uid, $uids, true)) {
                $headers[$uid] = $header;
            }
        }
        return $headers;
    }

    private function requireExtension(string $name): void
    {
        if ($this->readOnly || (!in_array($name, $this->extensions, true) && !in_array('IMAP4REV2', $this->extensions, true))) {
            throw new RuntimeException("Cannot safely modify mailbox. Requires writable access and IMAP $name.");
        }
    }

    public function moveOne(int $uid, string $target): void
    {
        if (!$this->moveChecked($uid, $target, true, false)) {
            throw new RuntimeException("UID $uid changed before move.");
        }
    }

    public function moveReviewed(int $uid, string $target, bool $markSeen): bool
    {
        return $this->moveChecked($uid, $target, false, $markSeen);
    }

    private function moveChecked(int $uid, string $target, bool $unreadOnly, bool $markSeen): bool
    {
        $this->requireExtension('MOVE');
        if ($target === '' || strcasecmp($target, $this->folder) === 0) {
            throw new RuntimeException('Invalid move destination.');
        }
        $criteria = ['UID', (string) $uid, 'UNDELETED'];
        if ($unreadOnly) {
            $criteria[] = 'UNSEEN';
        }
        if (!$this->findUids($criteria)) {
            return false;
        }
        if ($markSeen) {
            // A one-time release must not re-enter quarantine on the next unread scan.
            $this->store('\\Seen', $uid);
            if (!$this->findUids([...$criteria, 'SEEN'])) {
                throw new RuntimeException("Unable to mark UID $uid as read");
            }
        }
        $this->move($target, $uid);
        if ($this->findUids(['UID', (string) $uid])) {
            throw new RuntimeException("UID $uid still in source after MOVE.");
        }
        return true;
    }

    public function deleteBatch(array $uids): void
    {
        $this->requireExtension('UIDPLUS');
        $set = Str::set($uids);
        $this->store('\\Deleted', $uids);
        $this->send('UID EXPUNGE', [$set], $tag);
        $this->assertTaggedResponse($tag);
        if ($this->findUids(['UID', $set])) {
            throw new RuntimeException('Some requested UIDs were not removed.');
        }
    }
}
