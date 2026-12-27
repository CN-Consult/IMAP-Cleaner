<?php

namespace ImapCleaner\Mail;

final readonly class Message
{
    public function __construct(
        public MailAddress $sender,
        public string $displayName,
        public string $subject,
        public \DateTimeImmutable $date,
        private ?string $legacyId = null
    ) {
    }

    public function printableFrom(): string
    {
        $address = $this->sender->value;
        return $this->displayName === '' ? $address : "$this->displayName ($address)";
    }

    /** Preserve the keys of already counted messages in the JSON statistics. */
    public function uniqueIdentifier(): string
    {
        return $this->legacyId ?? md5(implode('+', [$this->printableFrom(), $this->subject, $this->date->format('Y-m-d_H:is')]));
    }
}
