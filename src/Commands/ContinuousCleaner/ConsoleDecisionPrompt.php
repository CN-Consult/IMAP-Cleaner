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
        $labels = [];
        foreach (Decision::options($message->sender) as $id => $decision) {
            $rule = $decision->newRule;
            $prefix = ucfirst($decision->verdict->value).'list';
            $labels[$id] = match ($rule?->scope) {
                RuleScope::Wildcard => "$prefix wildcard domain *.$rule->value",
                RuleScope::Domain => "$prefix domain $rule->value",
                RuleScope::Sender => "$prefix sender",
                null => 'Move to Spam folder',
            };
        }
        $subject = OutputFormatter::escape($message->subject);
        $sender = OutputFormatter::escape($message->printableFrom());
        $question = new ChoiceQuestion("How should I handle Mail <fg=blue>$subject</fg=blue> from $sender?", array_values($labels));
        $answer = $this->helper->ask($this->input, $this->output, $question);
        return array_search($answer, $labels, true) ?: throw new \RuntimeException('No decision received');
    }
}
