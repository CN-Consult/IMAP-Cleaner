<?php

namespace ImapCleaner\Imap;

/** One selected mailbox. UIDs are valid only within this UIDVALIDITY. */
interface ImapClient
{
    public ?int $uidValidity { get; }

    /** @return list<int> Unseen, undeleted messages in ascending UID order. */
    public function unreadUids(?string $since = null, ?int $minimumUid = null): array;

    public function isUnread(int $uid): bool;

    public function nextUid(): int;

    /** @return array<int,string> Headers keyed by UID. */
    public function readHeaders(array $uids): array;

    /** @return list<int> All undeleted messages, including messages read elsewhere. */
    public function activeUids(): array;

    public function moveReviewed(int $uid, string $target, bool $markSeen): bool;

    /** @return array{body:string, receivedAt:?string} */
    public function readPreview(int $uid): array;

    public function readHeader(int $uid): string;

    public function moveOne(int $uid, string $target): void;

    /** @return list<int> */
    public function before(string $date): array;

    public function deleteBatch(array $uids): void;

    public function disconnect(): void;
}
