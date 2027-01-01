<?php

namespace ImapCleaner\Mail;

final readonly class MailAddress
{
    public string $value;
    public string $domain;
    public string $local;

    public function __construct(string $address)
    {
        $this->value = DomainRules::address($address);
        $this->local = substr($this->value, 0, strrpos($this->value, '@'));
        $this->domain = substr($this->value, strrpos($this->value, '@') + 1);
    }
}
