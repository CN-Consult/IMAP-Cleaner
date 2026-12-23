<?php

namespace ImapCleaner\Commands\ContinuousCleaner;

use ImapCleaner\Commands\ContinuousCleaner\StatsDB\Database;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\Question;

class Account
{
    /** @var AccountConfiguration */
    private $config;
    private $output;
    private $input;
    private $statsDB;
    private $dryModeEnabled;
    private $knownUIDs;

    public function __construct(AccountConfiguration $_config, Database $_statsDB, InputInterface $_input, OutputInterface $_output)
    {
        $this->config = $_config;
        $this->statsDB = $_statsDB;
        $this->input = $_input;
        $this->output = $_output;
    }

    public function getInfoForStatus()
    {
        return ["email"=>$this->config->emailAddress,"accountName"=>$this->config->accountName];
    }

    public function isCleanupNeeded():bool
    {
        return true;
    }

    /**
     * Does the cleanup for the account.
     * It uses the account configuration to fetch all needed parameters to do the cleanup.
     * If the cleanup is done interactiveley it will ask what to do with unknown mails
     *
     * @param bool $_interactive If the cleanup should be done interactiveley.
     * @return void
     */
    public function doCleanup(StatusTracker $_statusTracker, QuestionHelper $_questionHelper, bool $_interactive = true, bool $_dryMode = true)
    {
        $_statusTracker->updateStatus("cleanup start");
        $this->dryModeEnabled = $_dryMode;
        $whiteList = new MailAddressList($this->output);
        $whiteList->loadAddressesFromDirectory($this->config->whitelistDirectory);

        $grayList = new MailAddressList($this->output);
        $grayList->loadAddressesFromDirectory($this->config->graylistDirectory);

        $blackList = new MailAddressList($this->output);
        $blackList->loadAddressesFromDirectory($this->config->blacklistDirectory);
        $_statusTracker->updateStatus("cleanup start");

        $mailParseHelper = new MailParseHelper();
        $maxNumDo = 200;
        $startI = 0;
        $_statusTracker->updateStatus("connecting");
        $mailboxIdentifier = "{" . $this->config->server . ":" . $this->config->imapPort . "/imap/ssl}". $this->config->mailbox;
        $this->output->write("Logging in... ");
        $imapConnection = imap_open($mailboxIdentifier, $this->config->emailAddress, $this->config->password);
        if ($imapConnection)
        {
            $this->output->writeln("done.");
            $this->output->writeln("Folder ".$this->config->mailbox." has ".imap_num_msg($imapConnection)." mails!");
            $this->output->write("Searching unread messages... ");
            $unreadMessageUIDs = imap_sort($imapConnection, SORTARRIVAL,true,SE_UID,'UNSEEN');
            $this->output->writeln("done.");
            for ($i=$startI; $i<count($unreadMessageUIDs); $i++)
            {
                $_statusTracker->updateStatus("processing");
                $currentMessageUID = $unreadMessageUIDs[$i];
                if (isset($this->knownUIDs[$currentMessageUID]))
                { //we have a mail that we already processed in the same run before, lets skip it
                    $maxNumDo++; //we increase that to handle numDo new Mails.
                    $this->output->write(".");
                    continue;
                }
                //$this->output->write(".");
                $rawHeaderString = imap_fetchheader($imapConnection,$unreadMessageUIDs[$i],FT_UID);
                $headers = (object)$mailParseHelper->parse_rfc822_headers($rawHeaderString);
                //var_dump($headers);
                //$headers = imap_headerinfo($imapConnection, 1);
                //$this->output->writeln("Imap headerinfo:");
                //var_dump($headers);
                //$mailInfo = new MailInfo($headers);
                try {
                    $mailInfo = new MailInfo($headers);
                    //$this->output->writeln($mailInfo);
                    if ($whiteList->isAddressKnown($mailInfo->fromAddress()))
                    {
                        //$this->output->writeln("");
                        $this->output->write("Known ");
                        $this->output->writeln($mailInfo);
                        $this->statsDB->incrementValue("mails_whitelisted",$mailInfo->dateTime(),1,$mailInfo->uniqueIdentifier());
                        $this->knownUIDs[$currentMessageUID]=true;
                        //we increase maxNumDo for every known file because we want to process 200 "bad mails"
                        $maxNumDo++;
                    }
                    else if ($grayList->isAddressKnown($mailInfo->fromAddress()))
                    { //we have a mail that is a gray mail, lets treat it accordingly
                        $this->output->writeln("Handling graylisted ".$mailInfo." and moving it to graylist-folder");
                        $this->moveToGrayListFolder($imapConnection,$currentMessageUID);
                        $this->statsDB->incrementValue("mails_graylisted",$mailInfo->dateTime());
                    }
                    else if ($blackList->isAddressKnown($mailInfo->fromAddress()))
                    { //we have a known spam sender, lets treat the mail as spam
                        $this->output->writeln("Handling blacklisted ".$mailInfo." and moving it to spam-folder");
                        $this->moveToSpam($imapConnection,$currentMessageUID);
                        $this->statsDB->incrementValue("mails_blacklisted",$mailInfo->dateTime());
                    }
                    else
                    { //we don't know the sender
                        if ($_interactive)
                        { //if we are in interactive mode we ask the user what to do with this mail
                            if (str_contains($mailInfo->fromAddress(),"@"))
                            { //we have an address containing a domain, we can use domain choices
                                $domain = explode("@",$mailInfo->fromAddress())[1];
                                $choices = ["Blacklist domain $domain",'Blacklist sender',"Graylist domain $domain",'Graylist sender',"Whitelist domain $domain",'Whitelist sender',"Move to Spam folder"];
                                if (substr_count($domain,".")>=2)
                                { //we have a domain with subdomains, allow to wildcard block the subdomains with increasing specificality
                                    $subdomainParts = explode(".",$domain);
                                    for ($i=1; $i<count($subdomainParts)-1; $i++)
                                    {
                                        $subdomainPart = $subdomainParts[$i];
                                        $domainEnding = "*.".$subdomainPart;
                                        for ($k=$i+1; $k<count($subdomainParts); $k++) $domainEnding.=".".$subdomainParts[$k];
                                        array_unshift($choices,"Blacklist wildcard domain $domainEnding");
                                    }
                                }

                            }
                            else
                            { //we could not detect a domain, so we cannot blacklist a domain, we must use other choices
                                $domain = null;
                                $choices = ['Blacklist sender','Graylist sender','Whitelist sender',"Move to Spam folder"];
                            }
                            $question = new ChoiceQuestion("How should I handle the $mailInfo?",$choices);
                            $userAnswer = $_questionHelper->ask($this->input,$this->output,$question);
                            switch ($userAnswer) {
                                case "Blacklist domain $domain":
                                    $blackList->addDomain($domain);
                                    $this->moveToSpam($imapConnection,$currentMessageUID);
                                    break;
                                case 'Blacklist sender':
                                    $blackList->addMailAddress($mailInfo->fromAddress(),$mailInfo->fromDisplayName());
                                    $this->moveToSpam($imapConnection,$currentMessageUID);
                                    break;
                                case "Graylist domain $domain":
                                    $grayList->addDomain($domain);
                                    $this->moveToGrayListFolder($imapConnection,$currentMessageUID);
                                    break;
                                case 'Graylist sender':
                                    $grayList->addMailAddress($mailInfo->fromAddress(),$mailInfo->fromDisplayName());
                                    $this->moveToGrayListFolder($imapConnection,$currentMessageUID);
                                    break;
                                case "Whitelist domain $domain":
                                    $whiteList->addDomain($domain);
                                    break;
                                case 'Whitelist sender':
                                    $whiteList->addMailAddress($mailInfo->fromAddress(),$mailInfo->fromDisplayName());
                                    break;
                                case 'Move to Spam folder':
                                    $this->moveToSpam($imapConnection,$currentMessageUID);
                                    break;
                                default:
                                    $this->output->writeln("Entering default case!");
                                    if (str_starts_with($userAnswer,"Blacklist wildcard domain "))
                                    {
                                        $wildcardDomain=str_replace("Blacklist wildcard domain ","",$userAnswer);
                                        $this->output->writeln("Wildcard domain is $wildcardDomain");
                                        $blackList->addDomain($wildcardDomain);
                                    }
                                    else throw new \Exception("You chosed an unknown value!");
                                    break;
                            }
                        }
                        else
                        { //by default, we flag mails from unknown senders as probably Spam
                            $this->output->writeln("Handling unknown ".$mailInfo." and moving it to probably-spam-folder");
                            $this->moveToProbablySpam($imapConnection,$currentMessageUID);
                        }
                        $this->statsDB->incrementValue("mails_unknown",$mailInfo->dateTime());
                    }
                    $this->statsDB->incrementValue("mails_processed",$mailInfo->dateTime());

                } catch (MailParseException $e)
                { //this means header does not contain an RFC 822 compatible from specification, lets try to find some info manually with raw headers.
                    $this->output->writeln("Caught Exception <error>".$e->getMessage()."</error>");
                    //$rawHeaderString = imap_fetchheader($imapConnection,$unreadMessageUIDs[$i]);
                    $rawHeaders = $mailParseHelper->parse_rfc822_headers($rawHeaderString);
                    $from = "Unknown";
                    if (isset($rawHeaders["from"])) $from = $rawHeaders["from"];
                    if (isset($rawHeaders["From"])) $from = $rawHeaders["From"];
                    if (isset($rawHeaders["FROM"])) $from = $rawHeaders["FROM"];
                    $this->output->writeln("<bg=yellow>Found a not well formed mail from '$rawHeaders[From]', moving it to SPAM!</bg=yellow>");
                    $this->moveToSpam($imapConnection,$currentMessageUID);
                }
                if ($i>$startI+$maxNumDo) break;
            }

            //var_dump($unreadMessageNumbers);
            //close the connection and expunge any left over messages
            $this->output->write("Having done enough, closing connection and expunging any mails not yet expunged... ");
            imap_close($imapConnection,CL_EXPUNGE);
            $this->output->writeln("Done");
        }
        else
        {
            $this->output->writeln("Could not open IMAP connection: ".imap_last_error());
        }

    }

    /**
     * Moves a mail to a given folder.
     * By default, it makes an extensive check to make sure that moving the mail really succeeded by searching for the mail
     * in the target folder.
     *
     * @param resource $_imapConnection The imap connection to use
     * @param string $_mailUID The UID of the mail that should be moved
     * @param string $_destinationFolder The destination folder where the mail should be moved to.
     * @param bool $_checkResult If the result should be checked explicitly or not. (See above)
     * @return bool
     */
    private function moveMail($_imapConnection, string $_mailUID, string $_destinationFolder, bool $_checkResult = true)
    {
        if ($this->dryModeEnabled) {
            $this->output->writeln("Simulating move of mail $_mailUID to $_destinationFolder...");
            return true;
        }
        else $this->output->writeln("Moving mail $_mailUID to $_destinationFolder...");
        if (imap_mail_move($_imapConnection,$_mailUID,$_destinationFolder,CP_UID))
        {
            if ($_checkResult)
            {
                $this->output->writeln("Warning, checking the result of moved mails is not yet implemented!");
            }
            return true;
        }
        else
        {
            return false;
        }
    }

    /**
     * Move the given mail to the graylist folder.
     * @param resource $_imapConnection The imap-connection that should be reused
     * @param string $_mailUID The uid of the mail that should be moved
     * @return bool True on success, false otherwise
     */
    private function moveToGrayListFolder($_imapConnection, string $_mailUID)
    {
        return $this->moveMail($_imapConnection,$_mailUID,$this->config->graylistTargetFolder,true);
    }

    /**
     * Move the given mail to the spam folder
     * @param resource $_imapConnection The imap-connection that should be reused
     * @param string $_mailUID The uid of the mail that should be moved
     * @return bool True on success, false otherwise
     */
    private function moveToSpam($_imapConnection, string $_mailUID)
    {
        return $this->moveMail($_imapConnection,$_mailUID,$this->config->spamTargetFolder);
    }

    /**
     * Move the given mail to the probably-spam folder
     * @param resource $_imapConnection The imap-connection that should be reused
     * @param string $_mailUID The uid of the mail that should be moved
     * @return bool True on success, false otherwise
     */
    private function moveToProbablySpam($_imapConnection, string $_mailUID)
    {
        return $this->moveMail($_imapConnection,$_mailUID,$this->config->probablySpamTargetFolder);
    }

}