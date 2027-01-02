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
use ImapCleaner\Storage\ScanCache;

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
        private ?Shutdown $shutdown = null,
        private ?ScanCache $cache = null
    ) {
    }

    public function scan(): void
    {
        $this->status->updateStatus('loading rules');
        $rulesHash = $this->dryRun ? $this->cache?->simulation()?->rulesHash() : null;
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
            $this->processUnread($client, $decisions, $rulesHash);
        } finally {
            $client->disconnect();
        }
    }

    private function processUnread(ImapClient $client, DecisionService $decisions, ?string $rulesHash): void
    {
        $this->status->updateStatus('processing');
        if (!$this->dryRun && !$client->uidValidity) {
            throw new \RuntimeException('Missing UIDVALIDITY');
        }
        $uids = $this->cache?->candidates($client) ?? $client->unreadUids();
        if (!$client->uidValidity || $client->uidValidity !== $this->uidValidity) {
            $this->allowed = [];
            $this->uidValidity = $client->uidValidity;
        }
        $this->allowed = array_intersect_key($this->allowed, array_flip($uids));
        $simulation = array_fill_keys(array_column(Verdict::cases(), 'value'), 0);
        $single = $this->cache?->singleDecisions($client->uidValidity) ?? [];
        $unknown = [];
        $handled = $done = 0;
        $total = count($uids);
        $this->status->progress(0, $total);
        foreach (array_chunk(array_reverse($uids), 100) as $batch) {
            if ($this->shutdown?->requested) {
                return;
            }
            $pending = [];
            foreach ($batch as $uid) {
                if (!isset($this->allowed[$uid]) || $decisions->classify($this->allowed[$uid]) !== Verdict::Allow) {
                    $pending[] = $uid;
                }
            }
            $done += count($batch) - count($pending);
            $messages = $this->messages($client, $pending);
            $recorded = !$this->dryRun && $pending ? $this->cache?->recordedAllows($client->uidValidity, $pending) : [];
            foreach ($pending as $uid) {
                if ($this->shutdown?->requested) {
                    return;
                }
                $message = $messages[$uid];
                $choice = null;
                $override = isset($single[$uid]) ? Verdict::from($single[$uid]) : null;
                if (!$override && $this->prompt && $message && $decisions->classify($message->sender) === Verdict::Review) {
                    $this->status->updateStatus('awaiting decision');
                    $choice = ($this->prompt)($message);
                    $this->status->updateStatus('processing');
                }
                $verdict = $decisions->process($client, $uid, $message, $choice, $override);
                $target = $decisions->target($verdict);
                $simulation[$verdict->value]++;
                if ($rulesHash !== null && $verdict === Verdict::Review) {
                    $unknown[] = $uid;
                }
                if (!$this->cache) {
                    ($this->log)(($this->dryRun ? 'Dry run: ' : '')."UID $uid: $verdict->value".($target === null ? '' : " -> $target"));
                }
                if (!$this->dryRun) {
                    if ($verdict !== Verdict::Allow || !isset($recorded[$uid])) {
                        $rule = $message && !$override ? $decisions->matchingRule($message->sender) : null;
                        $this->stats->record($this->config->mailbox, $client->uidValidity, $uid, $message, $verdict, $target, $rule, $choice, $override !== null, $override ? $this->cache->decisionRun($client->uidValidity, $uid) : null);
                    }
                    if (!$override && $verdict === Verdict::Allow && $message) {
                        $this->allowed[$uid] = $message->sender;
                    }
                }
                $this->status->progress(++$done, $total);
                if (!$this->dryRun && $target !== null && ++$handled >= 200) {
                    ($this->log)("Inbox batch: $done/$total checked, $handled moved");
                    return;
                }
            }
            $this->status->progress($done, $total);
        }
        if ($this->dryRun) {
            if ($rulesHash !== null && !$this->cache->simulation()->publish($this->cache->revision, $client->uidValidity, $rulesHash, $unknown)) {
                return;
            }
            $this->status->simulation($simulation);
        }
    }

    private function messages(ImapClient $client, array $uids): array
    {
        if (!$uids) {
            return [];
        }
        $cached = $this->cache?->load($client->uidValidity, $uids) ?? [];
        $missing = array_values(array_diff($uids, array_keys($cached)));
        if (!$missing) {
            return $cached;
        }
        $headers = $client->readHeaders($missing);
        $parser = new HeaderParser();
        $fresh = [];
        foreach ($missing as $uid) {
            $header = $headers[$uid] ?? throw new \RuntimeException("Missing header for UID $uid");
            try {
                $fresh[$uid] = $parser->parse($header);
            } catch (MailParseException $e) {
                $fresh[$uid] = null;
            }
        }
        $this->cache?->save($client->uidValidity, $fresh);
        return $cached + $fresh;
    }
}
