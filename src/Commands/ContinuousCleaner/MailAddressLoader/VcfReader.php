<?php

namespace ImapCleaner\Commands\ContinuousCleaner\MailAddressLoader;

use Sabre\VObject\Reader;
use Sabre\VObject\Splitter\VCard;

class VcfReader extends BaseReader
{

    public function canRead(string $_filename): bool
    {
        if (str_ends_with($_filename,".vcf")) return true;
        else return false;
    }

    public function readAddressesFrom(string $_filename): array
    {
        if (!is_readable($_filename)) throw new \Exception("File $_filename is not readable!");#
        $addresses = [];

        $splitter = new VCard(fopen($_filename,'r'));

        while($vcard = $splitter->getNext()) {
            //if ($vcard->FN=="Johann Richert")
            //{
                //var_dump($vcard);
                //echo $vcard->FN." ";
                if (is_iterable($vcard->EMAIL))
                {
                    foreach ($vcard->EMAIL as $email)
                    {
                        $addresses[(string)$email] = $vcard->FN;
                        //echo $email." ";
                    }
                }
                //else $addresses[(string)$vcard->EMAIL] = $vcard->FN;
                //echo "\n";
                //exit();
            //}

        }
        return $addresses;
    }
}