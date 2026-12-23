<?php

namespace ImapCleaner\Commands\ContinuousCleaner;

use ImapCleaner\Commands\ContinuousCleaner\MailAddressLoader\BaseReader;
use ImapCleaner\Commands\ContinuousCleaner\MailAddressLoader\DomainReader;
use ImapCleaner\Commands\ContinuousCleaner\MailAddressLoader\ListReader;
use ImapCleaner\Commands\ContinuousCleaner\MailAddressLoader\VcfReader;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Contains a list of mail addresses and allows to check if mail-adresses are contained in the list.
 * It can also load known domains from files, and it will return true for all addresses of known domains.
 * There is special mechanism to dynamically add addresses or domains to the list at runtime and
 * make sure that they are persisted:
 * If the given directory contains a file named dynamic.list it is considered to be the dynamic list of addresses.
 * If the given directory contains a file named dynmaic.domains it is considered to be the list of dynamic domains.
 * When the addMailAddress() or addDomain() methods are used, these items are appended to these files so that they are
 * available later on.
 * \b Note: It is still allowed to have multiple .list or .domain files, but the dynamically added addresses or domains will only be
 * added to the dynamic.* files.
 */
class MailAddressList
{
    private $output;
    private $mailAddresses;
    /** @var ListReader */
    private $dynamicList;
    /** @var DomainReader */
    private $dynamicDomains;
    /**
     * @var DomainReader[]
     */
    private $domainLists;

    public function __construct(OutputInterface $_output)
    {
        $this->output = $_output;
        $this->mailAddresses = [];
    }

    /**
     * Load addresses from the given \c $_directory.
     * Supported formats currently are .list .vcf and .domains
     * @param string $_directory The directory to load addresses from
     * @return void
     */
    public function loadAddressesFromDirectory(string $_directory)
    {

        //we first automatically create the dynamic files if they do not yet exist:
        if (!is_file($_directory."/dynamic.list")) {
            touch($_directory."/dynamic.list");
        }
        if (!is_file($_directory."/dynamic.domains")) {
            touch($_directory."/dynamic.domains");
        }

        $this->output->writeln("Loading Mail Addresses from $_directory...");
        /** @var BaseReader[] $readers */
        $readers = [new VcfReader(), new ListReader(), new DomainReader()];
        $filesInDir = glob($_directory."/*.*");
        arsort($filesInDir);

        foreach ($filesInDir as $filename) {
            $couldRead = false;
            $numLoaded = 0;
            $numNewAddresses = 0;
            if (str_ends_with($filename, "dynamic.list")) { //special handling for the dynamic list
                $this->dynamicList = new ListReader();
                $dynamicMailAddresses = $this->dynamicList->readAddressesFrom($filename);
                $numLoaded = count($dynamicMailAddresses);
                $this->mailAddresses = array_merge($this->mailAddresses, $dynamicMailAddresses);
                $this->output->writeln("Loaded $numLoaded addresses from <info>dynamic.list</info>");
            } elseif (str_ends_with($filename, "dynamic.domains")) { //special handling for the dynamic domains list
                $this->dynamicDomains = new DomainReader();
                $this->dynamicDomains->readAddressesFrom($filename);
                $this->domainLists[] = $this->dynamicDomains;
            } else { //normal files are simply read
                $wasDomainLoad = false;
                $couldRead = false;
                foreach ($readers as $reader) {
                    if ($reader->canRead($filename)) {
                        $mailAddresses = $reader->readAddressesFrom($filename);
                        if ($reader instanceof DomainReader) { //special handling for domain lists, we must save them because matching is done differently
                            $this->domainLists[] = clone $reader;
                        }
                        $numLoaded = count($mailAddresses);
                        $numExisting = count($this->mailAddresses);
                        $this->mailAddresses = array_merge($this->mailAddresses, $mailAddresses);
                        $numNewAddresses = count($this->mailAddresses) - $numExisting;
                        $couldRead = true;
                        if ($reader instanceof DomainReader) {
                            $wasDomainLoad = true;
                        }
                        break;
                    }
                }
                if (!$wasDomainLoad) {
                    if ($couldRead) {
                        $this->output->writeln("Loaded $numLoaded addresses from <info>$filename</info> of which $numNewAddresses where new addresses.");
                    } else {
                        $this->output->writeln("Skipped unsupported file $filename");
                    }
                }
            }
        }

        $numDomains = 0;
        foreach ($this->domainLists as $domainList) {
            $numDomains += $domainList->numberOfDomains();
        }
        $this->output->writeln("Loading complete, we have <info>".count($this->mailAddresses). "</info> known mail-addresses and <info>$numDomains</info> known domains");

    }

    /**
     * Checks to see if a given mail address is known.
     * This checks all loaded mail address lists first, and then it checks if the address is from one of the known domains
     * @param string $_mailAddress The mailadress that should be checked
     * @return bool
     */
    public function isAddressKnown(string $_mailAddress): bool
    {
        if (isset($this->mailAddresses[$_mailAddress])) {
            return true;
        } else {
            foreach ($this->domainLists as $domainList) {
                if ($domainList->doesMailAddressMatch($_mailAddress)) {
                    return true;
                }
            }
        }
        //we have not found anything, so we must return false
        return false;
    }

    /**
     * Adds the given \c $_mailAddress to the dynamic list of known addresses. (dynamic.list)
     * @param string $_mailAddress The mailaddress to add.
     * @param string $_fullName The full name of the sender if available. If this is omitted, the mail-address is used instead.
     * @return void
     */
    public function addMailAddress(string $_mailAddress, string $_fullName = "")
    {
        //persist the email for later user
        $this->dynamicList->addMailAddress($_mailAddress, $_fullName);
        $fullName = $_fullName;
        if ($fullName == "") {
            $fullName = $_mailAddress;
        }
        //save it to our local array so that subsequent calls to isAddressKnown directly match
        $this->mailAddresses[$_mailAddress] = $fullName;
    }

    /**
     * Adds the given \c $_domain to the dynamic list of known domains. (dynamic.domains)
     * @param string $_domain The domain that should be added. If it does start with @ it will be automatically prepended.
     * @return void
     */
    public function addDomain(string $_domain)
    {
        $this->dynamicDomains->addDomain($_domain);
    }

}
