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
    private array $extensions;
    private string $folder;
    private bool $readOnly;

    public static function open(string $server, int $port, string $user, #[\SensitiveParameter] string $password, string $folder, bool $readOnly = false): self
    {
        $stream = new ImapStream();
        $session = new self($stream);
        $session->folder = $folder;
        $session->readOnly = $readOnly;
        try {
            $session->connect($server, $port, ['encryption' => 'ssl', 'timeout' => 6]);
            $stream->setTimeout(6);
            $session->login($user, $password);
            $session->extensions = array_map(static fn ($token) => strtoupper($token->value), $session->capability()->tokensAfter(2));
            $responses = $readOnly ? $session->examine($folder) : $session->select($folder);
            foreach ($responses as $line) {
                if (preg_match('/\[UIDVALIDITY (\d+)\]/i', (string) $line, $match)) {
                    $session->uidValidity = (int) $match[1];
                }
            }
            return $session;
        } catch (\Throwable $e) {
            $session->disconnect();
            throw $e;
        }
    }

    public function unreadUids(): array
    {
        return $this->findUids(['UNSEEN', 'UNDELETED']);
    }

    public function before(string $date): array
    {
        return $this->findUids(['UNDELETED', 'BEFORE', $date]);
    }

    private function findUids(array $criteria): array
    {
        return array_map(static fn ($token) => (int) $token->value, $this->search($criteria)->tokensAfter(2));
    }

    public function readHeader(int $uid): string
    {
        foreach ($this->bodyHeader($uid, true) as $response) {
            $fields = $response->tokenAt(3);
            if (!$fields instanceof \DirectoryTree\ImapEngine\Connection\Responses\Data\ListData) {
                continue;
            }
            if ((int) $fields->lookup('UID')?->value === $uid) {
                $header = $fields->lookup('[HEADER]')?->value;
                if (is_string($header)) {
                    return $header;
                }
            }
        }
        throw new RuntimeException("Missing header for UID $uid");
    }

    private function requireExtension(string $name): void
    {
        if ($this->readOnly || (!in_array($name, $this->extensions, true) && !in_array('IMAP4REV2', $this->extensions, true))) {
            throw new RuntimeException("Cannot safely modify mailbox. Requires writable access and IMAP $name.");
        }
    }

    public function moveOne(int $uid, string $target): void
    {
        $this->requireExtension('MOVE');
        if ($target === '' || strcasecmp($target, $this->folder) === 0) {
            throw new RuntimeException('Invalid move destination.');
        }
        if (!$this->findUids(['UID', (string) $uid, 'UNDELETED', 'UNSEEN'])) {
            throw new RuntimeException("UID $uid changed before move.");
        }
        $this->move($target, $uid);
        if ($this->findUids(['UID', (string) $uid])) {
            throw new RuntimeException("UID $uid still in source after MOVE.");
        }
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
