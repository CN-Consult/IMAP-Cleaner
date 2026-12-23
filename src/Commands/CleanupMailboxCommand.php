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


        $mailboxIdentifier = "{" . $server . ":" . $port . "/imap/ssl}$mailbox";
        $_output->write("Logging in... ");
        $imap = imap_open($mailboxIdentifier, $email, $password);
        if ($imap) {
            $_output->writeln("<info>Ok</info>");
            $now = time();
            $deleteBeforeDate = strtotime("- ".$_input->getOption("age"), $now);
            if ($deleteBeforeDate < $now) {
                $totalCount = imap_num_msg($imap);
                $oldMessages = imap_search($imap, "BEFORE ". date("d-M-Y", $deleteBeforeDate), SE_UID);
                if (is_array($oldMessages)) {
                    $numDeleteMessages = count($oldMessages);
                    if ($_output->isVerbose()) {
                        $_output->writeln("Found <info>$numDeleteMessages</info> old Messages in mailbox <info>$mailbox</info>!");
                    }

                    /** @var \Symfony\Component\Console\Helper\QuestionHelper $helper */
                    $helper = $this->getHelper('question');
                    $confirmation = new ConfirmationQuestion("Do you want to continue and delete <info>" . count($oldMessages) . "</info> of <info>$totalCount</info> mails in <info>$mailbox</info> that are older than <info>" . date("Y-m-d", $deleteBeforeDate) . "</info>?\n<fg=red>This action is destructive and cannot be undone!</fg=red> Are you sure? ", false);
                    if ($helper->ask($_input, $_output, $confirmation)) {
                        $_output->writeln("Deleting!");
                        $progressBar = new ProgressBar($_output, $numDeleteMessages);
                        $progressBar->setFormat("very_verbose");
                        // Search results need not be consecutive or ordered by date.
                        foreach (array_chunk($oldMessages, 100) as $uids) {
                            if (!imap_delete($imap, implode(',', $uids), FT_UID)) {
                                throw new \RuntimeException('Failed to flag messages for deletion.');
                            }
                            $progressBar->advance(count($uids));
                        }

                        $progressBar->finish();
                        $_output->write("\nExpunging marked mails... ");
                        if (!imap_expunge($imap)) {
                            throw new \RuntimeException("Could not expunge messages.");
                        }
                        $_output->writeln("<info>Ok</info>");
                        imap_close($imap);
                        $_output->writeln("Finished! Deleted <fg=red>$numDeleteMessages</fg=red> old Messages!");

                        return 0;
                    } else {
                        $_output->writeln("Ok, not doing anything!");
                    }
                    return 0;
                } else {
                    $_output->writeln("Could not find any messages that are older than <info>" . date("Y-m-d", $deleteBeforeDate) . "</info>");
                }
            } else {
                $_output->writeln("Refusing to delete all messages in folder!");
            }

        } else {
            $_output->writeln("Failed connecting to $server:$port!");
        }
        return 1;
    }
}
