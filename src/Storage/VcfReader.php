<?php

namespace ImapCleaner\Storage;

use Sabre\VObject\Splitter\VCard;

class VcfReader
{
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
