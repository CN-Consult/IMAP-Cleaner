<?php

namespace ImapCleaner\Commands\ContinuousCleaner\StatsDB;

class Factory
{
    /**
     * Create a new StatsDB instance for the given mail-address
     * @param string $_accountMailAddress The mail-address to create the stats database for
     * @return Database The created database instance
     */
    public static function create(string $_accountMailAddress): Database
    {
        $statsDB = new Database(__DIR__."/../../../../data/statsDB/$_accountMailAddress/");
        $statsDB->defineValue("mails_processed", "The number of mails that where processed");
        $statsDB->defineValue("mails_whitelisted", "The number of mails that where whitelisted");
        $statsDB->defineValue("mails_graylisted", "The number of mails that where graylisted");
        $statsDB->defineValue("mails_blacklisted", "The number of mails that where blacklisted");
        $statsDB->defineValue("mails_unknown", "The number of mails that where unknown");

        return $statsDB;

    }
}
