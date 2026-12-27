<?php

namespace ImapCleaner\Worker;

use Closure;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Decision\DecisionService;
use ImapCleaner\Imap\ImapClient;
use ImapCleaner\Imap\MailServer;
use ImapCleaner\Mail\HeaderParser;
use ImapCleaner\Mail\MailAddress;
use ImapCleaner\Mail\MailParseException;
use ImapCleaner\Mail\Message;
use ImapCleaner\Statistics\Database;
use ImapCleaner\Storage\RuleRepository;

final class MailboxScanner
{
    /** @var array<int, MailAddress> */
    private array $allowed = [];
    private ?int $uidValidity = null;

    /**
     * @param Closure(string):void $log
     * @param null|Closure(Message):string $prompt
     */
    public function __construct(
        private AccountConfiguration $config,
        private MailServer $server,
        private RuleRepository $rules,
        private Database $stats,
        private StatusTracker $status,
        private Closure $log,
        private ?Closure $prompt,
        private bool $dryRun,
        private ?Shutdown $shutdown = null
    ) {
    }

    public function scan(): void
    {
        $this->status->updateStatus('loading rules');
        $decisions = new DecisionService(
            $this->rules,
            $this->config->spamTargetFolder,
            $this->config->graylistTargetFolder,
            $this->config->probablySpamTargetFolder,
            $this->dryRun
        );
        $this->status->updateStatus('connecting');
        $client = $this->server->open($this->config->mailbox, $this->dryRun);
        try {
            $this->status->connected();
            $this->processUnread($client, $decisions);
        } finally {
            $client->disconnect();
        }
    }

    private function processUnread(ImapClient $client, DecisionService $decisions): void
    {
        $this->status->updateStatus('processing');
        if (!$this->dryRun && !$client->uidValidity) {
            throw new \RuntimeException('Missing UIDVALIDITY');
        }
        $uids = $client->unreadUids();
        if (!$client->uidValidity || $client->uidValidity !== $this->uidValidity) {
            $this->allowed = [];
            $this->uidValidity = $client->uidValidity;
        }
        $this->allowed = array_intersect_key($this->allowed, array_flip($uids));
        $parser = new HeaderParser();
        $simulation = array_fill_keys(array_column(Verdict::cases(), 'value'), 0);
        $handled = 0;
        foreach (array_reverse($uids) as $uid) {
            if ($this->shutdown?->requested) {
                break;
            }
            $this->status->heartbeat();
            if (isset($this->allowed[$uid]) && $decisions->classify($this->allowed[$uid]) === Verdict::Allow) {
                continue;
            }

            try {
                $message = $parser->parse($client->readHeader($uid));
            } catch (MailParseException $e) {
                ($this->log)("UID $uid: ".$e->getMessage().'. Sending to review.');
                $message = null;
            }

            $choice = null;
            if ($this->prompt && $message && $decisions->classify($message->sender) === Verdict::Review) {
                $this->status->updateStatus('awaiting decision');
                $choice = ($this->prompt)($message);
                $this->status->updateStatus('processing');
            }
            $verdict = $decisions->process($client, $uid, $message, $choice);
            $target = $decisions->target($verdict);
            $simulation[$verdict->value]++;
            ($this->log)(($this->dryRun ? 'Dry run: ' : '')."UID $uid: $verdict->value".($target === null ? '' : " -> $target"));
            if (!$this->dryRun) {
                $rule = $message ? $decisions->matchingRule($message->sender) : null;
                $this->stats->record($this->config->mailbox, $client->uidValidity, $uid, $message, $verdict, $target, $rule, $choice);
                if ($verdict === Verdict::Allow && $message) {
                    $this->allowed[$uid] = $message->sender;
                }
            }
            if ($target !== null && ++$handled >= 200) {
                break;
            }
        }
        if ($this->dryRun) {
            $this->status->simulation($simulation);
        }
    }
}
