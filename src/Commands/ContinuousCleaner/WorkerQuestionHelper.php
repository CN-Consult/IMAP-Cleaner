<?php

namespace ImapCleaner\Commands\ContinuousCleaner;

use ImapCleaner\Worker\Shutdown;
use ImapCleaner\Worker\StatusTracker;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

/** Keep the worker observable while the terminal waits for a decision. */
final class WorkerQuestionHelper extends QuestionHelper
{
    public function __construct(private StatusTracker $status, private Shutdown $shutdown)
    {
    }

    protected function writePrompt(OutputInterface $output, Question $question): void
    {
        parent::writePrompt($output, $question);
        do {
            $read = [STDIN];
            $write = $except = null;
            $ready = stream_select($read, $write, $except, 1);
            if ($this->shutdown->requested) {
                throw new \RuntimeException('Review interrupted');
            }
            $this->status->heartbeat();
        } while ($ready === 0);
    }
}
