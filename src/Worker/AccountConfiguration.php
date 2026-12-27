<?php

namespace ImapCleaner\Worker;

class AccountConfiguration
{
    public $emailAddress;
    public $password;
    public $server;
    public $imapPort;
    public $accountName;
    public $mailbox;
    public $whitelistDirectory;
    public $graylistDirectory;
    public $blacklistDirectory;
    public $graylistTargetFolder;
    public $spamTargetFolder;
    public $probablySpamTargetFolder;

    public function identity(): string
    {
        return self::key($this->server, (int) $this->imapPort, $this->emailAddress);
    }

    public static function key(string $server, int $port, string $email): string
    {
        return hash('sha256', json_encode([strtolower($server), $port, strtolower($email)], JSON_THROW_ON_ERROR));
    }

    public function __construct($_emailAddress, $_server, $_password, $_accountName, $_mailbox, $_whitelistDirectory, $_grayListDirectory, $_blackListDirectory, $_spamTargetFolder, $_probablySpamFolder, $_grayListTargetFolder, $_imapPort = 993)
    {
        $this->emailAddress = $_emailAddress;
        $this->password = $_password;
        $this->server = $_server;
        $this->accountName = $_accountName;
        $this->mailbox = $_mailbox;
        $this->whitelistDirectory = $_whitelistDirectory;
        $this->graylistDirectory = $_grayListDirectory;
        $this->blacklistDirectory = $_blackListDirectory;
        $this->graylistTargetFolder = $_grayListTargetFolder;
        $this->spamTargetFolder = $_spamTargetFolder;
        $this->probablySpamTargetFolder = $_probablySpamFolder;
        $this->imapPort = $_imapPort;
    }

    /**
     * Create a configuration object from the provided config array
     * @param array $_config The configuration to use
     * @throws \Exception If the configuration does not contain all necessary configuration values
     */
    public static function createFromConfig(array $_config): AccountConfiguration
    {
        $requiredConfigs = ["email","server","password","accountName","whitelistDirectory","graylistDirectory","blacklistDirectory","graylistTargetFolder","spamTargetFolder","probablySpamTargetFolder"];
        //add default imap port if not set so that we can use it when constructing
        if (!isset($_config["port"])) {
            $_config["port"] = 993;
        }
        if (!isset($_config["mailbox"])) {
            $_config["mailbox"] = "INBOX";
        }
        $missingConfigs = [];
        foreach ($requiredConfigs as $requiredConfig) {
            if (!isset($_config[$requiredConfig])) {
                $missingConfigs[] = $requiredConfig;
            }
        }
        if (count($missingConfigs) > 0) {
            throw new \Exception("Account configuration incomplete! Missing configs: ".implode(", ", $missingConfigs));
        }
        return new AccountConfiguration($_config["email"], $_config["server"], $_config["password"], $_config["accountName"], $_config["mailbox"], $_config["whitelistDirectory"], $_config["graylistDirectory"], $_config["blacklistDirectory"], $_config["spamTargetFolder"], $_config["probablySpamTargetFolder"], $_config["graylistTargetFolder"], $_config["port"]);

    }

}
