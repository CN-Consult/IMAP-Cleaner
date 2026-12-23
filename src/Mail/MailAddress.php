<?php

namespace ImapCleaner\Mail;

final readonly class MailAddress
{
    public string $value;
    public string $domain;

    public function __construct(string $address)
    {
        $this->value = DomainRules::address($address);
        $this->domain = substr($this->value, strrpos($this->value, '@') + 1);
    }
}
