#!/usr/bin/env php
<?php

/**
 *
 * @file
 * @version 1.0
 * @copyright 2020 CN-Consult GmbH
 * @author Daniel Haas <daniel.haas@cn-consult.eu>
 * @license MIT
 */


require __DIR__ . '/vendor/autoload.php';

use ImapCleaner\Version;
use Symfony\Component\Console\Application;

$application = new Application("IMAP-Cleaner", Version::CURRENT);

$application->add(new \ImapCleaner\Commands\ListMailBoxesCommand());
$application->add(new \ImapCleaner\Commands\CleanupMailboxCommand());
$application->add(new \ImapCleaner\Commands\ContinuousCleanerCommand());

foreach (["import", "export", "backup", "restore"] as $operation) {
    $application->add(new \ImapCleaner\Commands\StorageCommand($operation));
}

foreach (["list", "interactive", "process"] as $operation) {
    $application->add(new \ImapCleaner\Commands\ReviewCommand($operation));
}
$application->add(new \ImapCleaner\Commands\DashboardCommand());

$application->run();
