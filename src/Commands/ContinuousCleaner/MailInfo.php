<?php

namespace ImapCleaner\Commands\ContinuousCleaner;

use DateTime;
use DateTimeImmutable;
use Exception;

/**
 * Represents easy to use information about a mail from the given headers.
 * __toString() converts it to a symfony console compatible output.
 */
class MailInfo
{
    private $froms;
    private $fromString;
    private $fromStringFormatted;
    private $subject;
    private $dateTime;

    /**
     * Construct a new MailInfo from the given \c $_headers
     * @param \stdClass $_headers The headers from a mail, obtained with imap_headerinfo()
     */
    public function __construct(\stdClass $_headers)
    {
        $from = $_headers->From ?? '';
        if (!is_string($from) || $from === '' || str_contains($from, "\0")) {
            throw new MailParseException('Missing or invalid From header');
        }
        $parsed = mailparse_rfc822_parse_addresses($from);
        if (!is_array($parsed) || count($parsed) !== 1 || empty($parsed[0]['address'])) {
            throw new MailParseException('Expected one sender');
        }
        try {
            $address = DomainRules::address($parsed[0]['address']);
        } catch (\InvalidArgumentException) {
            throw new MailParseException('Invalid sender');
        }
        if (!filter_var($address, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE)) {
            throw new MailParseException('Invalid sender');
        }
        $name = self::decode($parsed[0]['display'] ?? '');
        $this->froms = [['address' => $address, 'name' => $name]];
        $this->fromString = !$name || $name === $address ? $address : "$name ($address)";
        $this->fromStringFormatted = \Symfony\Component\Console\Formatter\OutputFormatter::escape($this->fromString);
        $this->subject = self::decode($_headers->Subject ?? '');
        $this->dateTime = new DateTimeImmutable();
        $date = $_headers->Date ?? '';
        if (is_string($date) && $date !== '' && !str_contains($date, "\0")) {
            foreach ([DATE_RFC2822.'*', 'd M Y H:i:s O*'] as $format) {
                $parsedDate = DateTimeImmutable::createFromFormat($format, $date);
                if ($parsedDate && !DateTimeImmutable::getLastErrors()) {
                    $this->dateTime = $parsedDate;
                    break;
                }
            }
        }
    }

    private static function decode(string $value): string
    {
        $parts = imap_mime_header_decode(str_replace("\0", '', $value));
        $text = $parts ? implode('', array_column($parts, 'text')) : $value;
        return preg_replace('/[\x00-\x1f\x7f]/', ' ', $text);
    }

    public function __toString(): string
    {
        $subject = \Symfony\Component\Console\Formatter\OutputFormatter::escape($this->subject);
        return "Mail <fg=blue>$subject</fg=blue> from $this->fromStringFormatted";
    }

    /**
     * Returns a printable (utf-8) encoded string with information of the sender of the mail in the form <displayname> (<emailaddress>)
     * If the mail contains multiple from addresses, they ar concatenated with ,.
     *
     * @return string A nice from string
     */
    public function printableFrom(): string
    {
        return $this->fromString;
    }

    /**
     * Returns the from-address (only the email address part) of the first from address.
     * Note: Technically it seems to be possible that a mail contains multiple from addresses.
     * @return string
     */
    public function fromAddress(): string
    {
        return $this->froms[0]["address"];
    }

    /**
     * Returns the display name of the first sender, or an empty string if no display name was present.
     * @return string
     */
    public function fromDisplayName(): string
    {
        if ($this->froms[0]["name"] == $this->froms[0]["address"]) {
            return "";
        } else {
            return $this->froms[0]["name"];
        }
    }

    /**
     * Returns the subject of the mail in utf-8 format.
     * It is decoded using imap_mime_header_decode()
     * @return string The subject in utf-8 encoding
     */
    public function subject(): string
    {
        return $this->subject;
    }

    /**
     * The date time the email was received
     * @return DateTimeImmutable
     */
    public function dateTime(): DateTimeImmutable
    {
        return $this->dateTime;
    }

    /**
     * Calculates a unique md5sum based identifier of the mail, usable to uniquely identify an email.
     * @return string
     */
    public function uniqueIdentifier(): string
    {
        return md5(implode("+", [
            $this->printableFrom(),
            $this->subject(),
            $this->dateTime()->format("Y-m-d_H:is")]));
    }
}
