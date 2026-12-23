<?php

namespace ImapCleaner\Commands\ContinuousCleaner\MailAddressLoader;

/**
 * The domain reader is a special address list reader that contains email domain names.
 * Because it can match many addresses it provides a custom match function to check if
 * a given mail-address is from one of the domains contained in the list.
 * It also supports wildcard-domains if the domain-name starts with a *. Then it will match all mail-addresses ending with that string.
 * Be careful when using this method to not be too unspecific!
 *
 */
class DomainReader extends ListReader
{
    private $domains = [];
    private $wildcardDomains = [];
    /**
     * @inheritDoc
     */
    public function canRead(string $_filename): bool
    {
        if (str_ends_with($_filename, ".domains")) {
            return true;
        } else {
            return false;
        }
    }

    /**
     * This implementation always returns an empty array because domain-lists do not contain mail-addresses.
     */
    public function readAddressesFrom(string $_filename): array
    {
        $allDomains = array_keys(parent::readAddressesFrom($_filename));
        foreach ($allDomains as $domain) {
            if (str_starts_with($domain, "@")) {
                $this->domains[] = $domain;
            } elseif (str_starts_with($domain, "*")) {
                $this->wildcardDomains[] = str_replace("*", "", $domain);
            }
        }
        return array();
    }

    /**
     * Checks if the given \c $_mailAddress does match with the domains in this list
     * @param string $_mailAddress The mailaddress to check
     * @return bool True if it matches to one of the domains in the list, false otherwise
     */
    public function doesMailAddressMatch(string $_mailAddress): bool
    {
        if (str_contains($_mailAddress, "@")) {
            $addressParts = explode("@", $_mailAddress);
            //first try the non-wildcard domains:
            $domain = "@".$addressParts[1];
            if (in_array($domain, $this->domains)) {
                return true;
            } else {
                foreach ($this->wildcardDomains as $wildcardDomain) {
                    if (str_ends_with($_mailAddress, $wildcardDomain)) {
                        return true;
                    }
                }
            }
        }
        //if we reach here, it means we have no match
        return false;
    }

    /**
     * Adds a domain to the list of domains contained in this file.
     *
     * @param string $_domain The domain that should be added to the list
     * @return bool true if the domain could be added to the list, false otherwise.
     */
    public function addDomain(string $_domain): bool
    {
        if (!str_starts_with($_domain, "@") && !str_starts_with($_domain, "*")) {
            $domain = "@".$_domain;
        } else {
            $domain = $_domain;
        }
        if (str_starts_with($domain, "@")) {
            $this->domains[] = $domain;
        }
        if (str_starts_with($domain, "*")) {
            $this->wildcardDomains[] = str_replace("*", "", $domain);
        }

        $listContents = file_get_contents($this->filename);
        $listContents .= "\n$domain";
        $listLength = strlen($listContents);
        if (file_put_contents($this->filename, $listContents) == $listLength) {
            return true;
        } else {
            return false;
        }

    }

    /**
     * Returns the number of domains this list contains.
     * @return int The number of domains in the list
     */
    public function numberOfDomains(): int
    {
        return count($this->domains) + count($this->wildcardDomains);
    }
}
