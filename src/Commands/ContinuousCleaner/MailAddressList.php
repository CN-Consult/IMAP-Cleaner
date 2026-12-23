<?php

namespace ImapCleaner\Commands\ContinuousCleaner;

use ImapCleaner\Commands\ContinuousCleaner\MailAddressLoader\DomainReader;
use ImapCleaner\Commands\ContinuousCleaner\MailAddressLoader\ListReader;
use ImapCleaner\Commands\ContinuousCleaner\MailAddressLoader\VcfReader;
use Symfony\Component\Console\Output\OutputInterface;

class MailAddressList
{
    private array $addresses = [];
    private DomainReader $domains;
    private ListReader $dynamic;

    public function __construct(private OutputInterface $output, private bool $readOnly = false)
    {
    }

    public function loadAddressesFromDirectory(string $directory): void
    {
        if (!is_dir($directory) || !is_readable($directory)) {
            throw new \RuntimeException("Cannot read rule directory $directory");
        }
        $this->addresses = [];
        $this->domains = new DomainReader();
        $this->dynamic = new ListReader();
        $files = glob($directory.'/*.*');
        if ($files === false) {
            throw new \RuntimeException("Cannot list rule directory $directory");
        }
        $dynamic = [$directory.'/dynamic.list', $directory.'/dynamic.domains'];
        // Load the writable targets last so each reader remembers its own path.
        foreach (array_merge(array_diff($files, $dynamic), $dynamic) as $file) {
            if (!file_exists($file)) {
                if ($this->readOnly) {
                    continue;
                }
                if (!touch($file)) {
                    throw new \RuntimeException("Cannot create rule file $file");
                }
            }
            foreach ([$this->dynamic, $this->domains, new VcfReader()] as $reader) {
                if (!$reader->canRead($file)) {
                    continue;
                }
                foreach ($reader->readAddressesFrom($file) as $address => $name) {
                    try {
                        $this->addresses[DomainRules::address($address)] = true;
                    } catch (\InvalidArgumentException) {
                        $this->output->writeln('Ignoring invalid address in '.basename($file));
                    }
                }
                break;
            }
        }
    }

    public function isAddressKnown(string $address): bool
    {
        try {
            return isset($this->addresses[DomainRules::address($address)]) || $this->domains->doesMailAddressMatch($address);
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    public function addMailAddress(string $address, string $fullName = ''): void
    {
        if (!$this->readOnly) {
            $address = DomainRules::address($address);
            $this->dynamic->addMailAddress($address, $fullName);
            $this->addresses[$address] = true;
        }
    }

    public function addDomain(string $domain): void
    {
        if (!$this->readOnly) {
            $this->domains->addDomain($domain);
        }
    }
}
