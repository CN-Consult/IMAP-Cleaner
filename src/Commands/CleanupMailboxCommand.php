<?php

/**
 *
 * @file
 * @version 2.11
 * @copyright 2020 CN-Consult GmbH
 * @author Daniel Haas <daniel.haas@cn-consult.eu>
 * @license MIT
 */

namespace ImapCleaner\Commands;

use DateTime;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * Cleans up old mails from the given Mailbox.
 */
#[\Symfony\Component\Console\Attribute\AsCommand('mailbox:cleanup')]
class CleanupMailboxCommand extends BaseImapCommand
{
    public function configure(): void
    {
        $this->setDescription("Cleans up old mails from the specified mailbox");
        parent::configure();
        $this->addArgument("mailbox", InputArgument::REQUIRED, "The name of the mailbox that should be cleaned up. The name should match with what mailbox:list outputs.");
        $this->addOption("age", "a", InputOption::VALUE_REQUIRED, "The minimum age of mails that should be deleted.", "1 year");
    }

    public function execute(InputInterface $_input, OutputInterface $_output): int
    {

        $email = $_input->getArgument("email");
        $server = $_input->getOption("server");
        $port = $_input->getOption("port");
        $password = $_input->getOption("password");
        $mailbox = $_input->getArgument("mailbox");


        $cutoff = strtotime('- '.$_input->getOption('age'));
        if (!$cutoff || $cutoff >= time()) {
            $_output->writeln('<error>Invalid age. Refusing deletion.</error>');
            return self::INVALID;
        }

        try {
            $imap = ContinuousCleaner\MailboxSession::open($server, (int) $port, $email, $password, $mailbox);
            $date = date('d-M-Y', $cutoff);
            $uids = $imap->findUids(['UNDELETED', 'BEFORE', $date]);
            $count = count($uids);
            if (!$count) {
                $_output->writeln("No messages before $date.");
                return self::SUCCESS;
            }

            /** @var \Symfony\Component\Console\Helper\QuestionHelper $helper */
            $helper = $this->getHelper('question');
            $confirmation = new ConfirmationQuestion("Permanently delete $count messages in $mailbox before $date? [y/N] ", false);
            if (!$helper->ask($_input, $_output, $confirmation)) {
                return self::SUCCESS;
            }
            $progress = new ProgressBar($_output, $count);
            foreach (array_chunk($uids, 100) as $batch) {
                $imap->deleteBatch($batch);
                $progress->advance(count($batch));
            }
            $progress->finish();
            $_output->writeln("\nDeleted $count messages.");
            return self::SUCCESS;
        } finally {
            if (isset($imap)) {
                $imap->disconnect();
            }
        }
    }
}
