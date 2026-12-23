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
        $this->froms = [];
        //var_dump($_headers);

        $parsedFroms = mailparse_rfc822_parse_addresses($_headers->From);
        if (isset($_headers->FROM)) {
            $parsedFroms = array_merge($parsedFroms, mailparse_rfc822_parse_addresses($_headers->FROM));
        }
        if (isset($_headers->from)) {
            $parsedFroms = array_merge($parsedFroms, mailparse_rfc822_parse_addresses($_headers->from));
        }
        if (count($parsedFroms) == 0 || !is_array($parsedFroms)) {
            //var_dump($_headers);
            throw new MailParseException("From '$_headers->From' is not parseable!");
        }
        foreach ($parsedFroms as $parsedFrom) {
            $displayParts = imap_mime_header_decode($parsedFrom["display"]);
            $displayName = "";
            foreach ($displayParts as $displayPart) {
                $displayName .= $displayPart->text;
            }

            $this->froms[] = ["name" => $displayName,
                            "address" => $parsedFrom["address"]];
        }

        $this->fromString = implode(", ", array_map(function ($from) {
            if ($from["name"] == $from["address"]) {
                return $from["address"];
            } else {
                return $from["name"]." (".$from["address"].")";
            }
        }, $this->froms));

        $this->fromStringFormatted = implode(", ", array_map(function ($from) {
            if ($from["name"] == $from["address"]) {
                return $from["address"];
            } else {
                return $from["name"]." (<info>".$from["address"]."</info>)";
            }
        }, $this->froms));


        $subjectParts = imap_mime_header_decode($_headers->Subject);
        foreach ($subjectParts as $subjectPart) {
            $this->subject .= $subjectPart->text;
        }
        if (!$this->subject) {
            $this->subject = "";
        }
        if (isset($_headers->Date)) {
            $formatsToTry[] = DateTime::RFC2822;
            $formatsToTry[] = DateTime::RFC2822." (e)";
            $formatsToTry[] = DateTime::RFC2822." #CEST#";
            $formatsToTry[] = "d M Y H:i:s O"; //29 Jun 2023 22:50:23 -0000
            $formatsToTry[] = DateTime::RFC2822."*";
            foreach ($formatsToTry as $format) {
                $dateTime = DateTimeImmutable::createFromFormat($format, $_headers->Date);
                if ($dateTime instanceof DateTimeImmutable) {
                    $this->dateTime = $dateTime;
                    break;
                }
            }
            if (!($this->dateTime instanceof DateTimeImmutable)) {
                var_dump($_headers);
                throw new MailParseException("Could not parse Date from email. Date was: $_headers->Date");
            }
        } else {
            $this->dateTime = new DateTimeImmutable();
        }


    }

    public function __toString()
    {
        return "Mail <fg=blue>$this->subject</fg=blue> from $this->fromStringFormatted";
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
