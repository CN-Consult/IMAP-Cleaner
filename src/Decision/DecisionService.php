<?php

namespace ImapCleaner\Decision;

use ImapCleaner\Classification\Classifier;
use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Imap\ImapClient;
use ImapCleaner\Mail\MailAddress;
use ImapCleaner\Mail\Message;
use ImapCleaner\Storage\RuleRepository;

/** One rule snapshot per scan. Learned rules apply immediately to subsequent messages. */
final class DecisionService
{
    private Classifier $classifier;

    public function __construct(
        private RuleRepository $rules,
        private string $spamFolder,
        private string $grayFolder,
        private string $reviewFolder,
        private bool $dryRun
    ) {
        $this->classifier = new Classifier($rules->all());
    }

    public function matchingRule(MailAddress $address): ?Rule
    {
        return $this->classifier->match($address);
    }

    public function classify(MailAddress $address): Verdict
    {
        return $this->matchingRule($address)?->verdict ?? Verdict::Review;
    }

    public function target(Verdict $verdict): ?string
    {
        return match ($verdict) {
            Verdict::Allow => null,
            Verdict::Gray => $this->grayFolder,
            Verdict::Spam => $this->spamFolder,
            Verdict::Review => $this->reviewFolder,
        };
    }

    /** Only accept IDs offered for this address. Never accept arbitrary patterns from a UI. */
    public function process(ImapClient $client, int $uid, ?Message $message, ?string $choice = null, ?Verdict $override = null): Verdict
    {
        $verdict = $override ?? ($message ? $this->classify($message->sender) : Verdict::Review);
        $decision = Decision::once($verdict);
        if ($choice !== null) {
            if (!$message || $verdict !== Verdict::Review) {
                throw new \LogicException('Only unknown senders can be classified manually.');
            }
            $decision = Decision::options($message->sender)[$choice] ?? throw new \InvalidArgumentException('Invalid decision');
        }
        if (!$this->dryRun) {
            if ($decision->newRule) {
                $this->rules->save($decision->newRule, $message->displayName);
                $this->classifier->add($decision->newRule);
            }
            $folder = $this->target($decision->verdict);
            if ($folder !== null) {
                $client->moveOne($uid, $folder);
            }
        }
        return $decision->verdict;
    }
}
