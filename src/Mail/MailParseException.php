<?php

namespace ImapCleaner\Mail;

class MailParseException extends \RuntimeException
{
    public function __construct(public readonly string $issue, public readonly string $subject)
    {
        parent::__construct('Sender address is '.$issue);
    }
}
