<?php

namespace ImapCleaner\Commands\ContinuousCleaner\MailAddressLoader;

use Sabre\VObject\Reader;
use Sabre\VObject\Splitter\VCard;

class VcfReader extends BaseReader
{
    public function canRead(string $_filename): bool
    {
        if (str_ends_with($_filename, ".vcf")) {
            return true;
        } else {
            return false;
        }
    }

    public function readAddressesFrom(string $_filename): array
    {
        $stream = fopen($_filename, 'r');
        if (!$stream) {
            throw new \RuntimeException("Cannot read $_filename");
        }
        $addresses = [];
        try {
            $splitter = new VCard($stream);
            while ($vcard = $splitter->getNext()) {
                $names = $vcard->select('FN');
                foreach ($vcard->select('EMAIL') as $email) {
                    $addresses[(string) $email] = (string) (reset($names) ?: $email);
                }
            }
        } finally {
            fclose($stream);
        }
        return $addresses;
    }
}
