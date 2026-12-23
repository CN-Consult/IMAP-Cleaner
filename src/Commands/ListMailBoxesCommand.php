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

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Lists the mailboxes in an IMAP account.
 * This is useful to get the names and paths of the Mailboxes that exist in a specified account
 */
#[\Symfony\Component\Console\Attribute\AsCommand('mailbox:list')]
class ListMailBoxesCommand extends BaseImapCommand
{
    public function configure(): void
    {
        $this->setDescription("Lists all mailboxes");
        parent::configure();
        $this->addOption("noCounts", null, InputOption::VALUE_NONE, "Skip counting the number of mails per mailbox");
    }

    public function execute(InputInterface $_input, OutputInterface $_output): int
    {
        $folders = $this->server($_input)->folders(!$_input->getOption('noCounts'));
        $result = self::SUCCESS;
        $_output->writeln('These are your mailboxes:');
        foreach ($folders as $name => $count) {
            $suffix = $count === null ? '' : " ($count)";
            if ($count === false) {
                $result = self::FAILURE;
                $suffix = ' (count unavailable)';
            }
            $_output->writeln(" - $name$suffix", OutputInterface::OUTPUT_RAW);
        }
        return $result;
    }
}
