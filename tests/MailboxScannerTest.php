<?php

use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Imap\ImapClient;
use ImapCleaner\Imap\MailServer;
use ImapCleaner\Mail\MailAddress;
use ImapCleaner\Statistics\Database;
use ImapCleaner\Storage\RuleRepository;
use ImapCleaner\Worker\AccountConfiguration;
use ImapCleaner\Worker\MailboxScanner;
use ImapCleaner\Worker\StatusTracker;
use PHPUnit\Framework\MockObject\Runtime\PropertyHook;
use PHPUnit\Framework\TestCase;

final class MailboxScannerTest extends TestCase
{
    public function testCachedPermissionExpiresWhenUidValidityChanges(): void
    {
        $config = AccountConfiguration::createFromConfig(parse_ini_file(__DIR__.'/fixtures/account.ini'));
        $rules = $this->createStub(RuleRepository::class);
        $rules->method('all')->willReturn([Rule::sender(Verdict::Allow, new MailAddress('friend@example.org'))]);

        $original = $this->createMock(ImapClient::class);
        $original->method(PropertyHook::get('uidValidity'))->willReturn(1);
        $original->method('unreadUids')->willReturn([5]);
        $original->expects($this->once())->method('readHeaders')->with([5])->willReturn([5 => "From: friend@example.org\r\n"]);
        $original->expects($this->never())->method('moveOne');
        $original->expects($this->exactly(2))->method('disconnect');

        $replacement = $this->createMock(ImapClient::class);
        $replacement->method(PropertyHook::get('uidValidity'))->willReturn(2);
        $replacement->method('unreadUids')->willReturn([5]);
        $replacement->expects($this->once())->method('readHeaders')->with([5])->willReturn([5 => "From: stranger@example.org\r\n"]);
        $replacement->expects($this->once())->method('moveOne')->with(5, 'Review');
        $replacement->expects($this->once())->method('disconnect');

        $server = $this->createMock(MailServer::class);
        $server->expects($this->exactly(3))->method('open')->with('INBOX', false)->willReturn($original, $original, $replacement);
        $stats = $this->createMock(Database::class);
        $stats->expects($this->exactly(2))->method('record');
        $scanner = new MailboxScanner(
            $config,
            $server,
            $rules,
            $stats,
            $this->createStub(StatusTracker::class),
            static fn (string $line) => null,
            null,
            false
        );
        $scanner->scan();
        $scanner->scan();
        $scanner->scan();
    }
}
