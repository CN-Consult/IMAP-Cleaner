<?php

require __DIR__.'/../../access.php';

//include the autoloader so that all classes can be used
require_once(__DIR__."/../../../../../vendor/autoload.php");

// Only the accounts configured for this installation have chart navigation.
$status = json_decode(file_get_contents(__DIR__."/../../../../../data/status.json"));
$accountEmail = $status->accounts[0]->email ?? null;
if (!$accountEmail) {
    http_response_code(503);
    exit;
}

$id = $status->accounts[0]->id ?? null;
if (isset($_GET['account'])) {
    $id = filter_var($_GET['account'], FILTER_VALIDATE_INT);
    if (!$id || !in_array($id, array_column($status->accounts, 'id'), true)) {
        http_response_code(404);
        exit;
    }
}
$store = $id === null ? \ImapCleaner\Storage\SqliteStore::open(':memory:') : \ImapCleaner\Storage\SqliteStore::read();
return new \ImapCleaner\Statistics\Database($store, $id ?? 0);
