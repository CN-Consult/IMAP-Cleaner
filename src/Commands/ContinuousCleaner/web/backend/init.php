<?php

require __DIR__.'/../../access.php';

//include the autoloader so that all classes can be used
require_once(__DIR__."/../../../../../vendor/autoload.php");

// The worker currently handles one account. Use its identity for all statistics.
$status = json_decode(file_get_contents(__DIR__."/../../../../../data/status.json"));
$accountEmail = $status->accounts[0]->email ?? null;
if (!$accountEmail) {
    http_response_code(503);
    exit;
}

$id = $status->accounts[0]->id ?? null;
$store = $id === null ? \ImapCleaner\Storage\SqliteStore::open(':memory:') : \ImapCleaner\Storage\SqliteStore::read();
return new \ImapCleaner\Statistics\Database($store, $id ?? 0);
