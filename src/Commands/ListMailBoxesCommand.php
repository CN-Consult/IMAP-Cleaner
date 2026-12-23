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
        $doCounts = true;

        $email = $_input->getArgument("email");
        $server = $_input->getOption("server");
        $port = $_input->getOption("port");
        $password = $_input->getOption("password");
        if ($_input->getOption("noCounts")) {
            $doCounts = false;
        }


        $mailboxIdentifier = "{" . $server . ":" . $port . "/imap/ssl}";
        $_output->write("Logging in... ");
        $imap = imap_open($mailboxIdentifier, $email, $password, OP_HALFOPEN | OP_READONLY, 1);
        if (!$imap) {
            $_output->writeln("Failed connecting to $server:$port!");
            return self::FAILURE;
        }
        try {
            $mailboxes = imap_getmailboxes($imap, $mailboxIdentifier, "*");
            if ($mailboxes === false) {
                $_output->writeln("Unable to list folders: ".imap_last_error(), OutputInterface::OUTPUT_RAW);
                return self::FAILURE;
            }
            $_output->writeln("These are your mailboxes:");
            $result = self::SUCCESS;
            foreach ($mailboxes as $mailbox) {
                $name = str_replace($mailboxIdentifier, "", $mailbox->name);
                $count = '';
                if ($doCounts && !($mailbox->attributes & LATT_NOSELECT)) {
                    $status = imap_status($imap, $mailbox->name, SA_MESSAGES);
                    if ($status === false) {
                        $result = self::FAILURE;
                        $count = ' (count unavailable)';
                    } else {
                        $count = " ($status->messages)";
                    }
                }
                $_output->writeln(" - $name$count", OutputInterface::OUTPUT_RAW);
            }
            return $result;
        } finally {
            imap_close($imap);
        }
    }
}
