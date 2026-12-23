<?php

//include the autoloader so that all classes can be used
require_once(__DIR__."/../../../../../vendor/autoload.php");

// The worker currently handles one account. Use its identity for all statistics.
$status = json_decode(file_get_contents(__DIR__."/../../../../../data/status.json"));
$accountEmail = $status->accounts[0]->email ?? null;
if (!$accountEmail) {
    http_response_code(503);
    exit;
}

return $accountEmail;
