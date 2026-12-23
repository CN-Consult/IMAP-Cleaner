<?php

namespace ImapCleaner\Imap;

/** One selected mailbox. UIDs are valid only within this UIDVALIDITY. */
interface ImapClient
{
    public ?int $uidValidity { get; }

    /** @return list<int> Unseen, undeleted messages in ascending UID order. */
    public function unreadUids(): array;

    public function readHeader(int $uid): string;

    public function moveOne(int $uid, string $target): void;

    /** @return list<int> */
    public function before(string $date): array;

    public function deleteBatch(array $uids): void;

    public function disconnect(): void;
}
