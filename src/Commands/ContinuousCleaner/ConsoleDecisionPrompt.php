<?php

namespace ImapCleaner\Commands\ContinuousCleaner;

use ImapCleaner\Classification\RuleScope;
use ImapCleaner\Decision\Decision;
use ImapCleaner\Mail\Message;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;

final readonly class ConsoleDecisionPrompt
{
    public function __construct(private QuestionHelper $helper, private InputInterface $input, private OutputInterface $output)
    {
    }

    public function __invoke(Message $message): string
    {
        return $this->ask($message, null);
    }

    public function review(?Message $message, int $id): string
    {
        return $this->ask($message, $id);
    }

    private function ask(?Message $message, ?int $id): string
    {
        $labels = [];
        foreach ($message ? Decision::options($message->sender) : [] as $key => $decision) {
            $rule = $decision->newRule;
            $prefix = ucfirst($decision->verdict->value).'list';
            $labels[$key] = match ($rule?->scope) {
                RuleScope::AddressGlob, RuleScope::DomainGlob => "$prefix pattern $rule->value",
                RuleScope::Wildcard => "$prefix wildcard domain *.$rule->value".($rule->isBroad() ? ' [Warning: entire public suffix]' : ''),
                RuleScope::Domain => "$prefix domain $rule->value",
                RuleScope::Sender => "$prefix sender",
                null => 'Move to Spam folder',
            };
        }
        if ($id !== null) {
            $labels['spam:once'] = 'Move to Spam folder';
            $labels['allow:once'] = 'Release once to inbox (mark as read)';
            $labels['later'] = 'Decide later';
        }
        $subject = OutputFormatter::escape($message?->subject ?? "Review #$id");
        $sender = OutputFormatter::escape($message?->printableFrom() ?? '[unknown sender]');
        $question = new ChoiceQuestion("How should I handle Mail <fg=blue>$subject</fg=blue> from $sender?", array_values($labels));
        $answer = $this->helper->ask($this->input, $this->output, $question);
        return array_search($answer, $labels, true) ?: throw new \RuntimeException('No decision received');
    }
}
