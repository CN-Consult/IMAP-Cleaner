<?php

// Liveness of HTTP, FastCGI and the manager, independent of upstream IMAP.
header('Content-Type: text/plain');
header('Cache-Control: no-store');
$path = dirname(__DIR__, 4).'/data/status.json';
$state = json_decode((string) @file_get_contents($path), true);
if (($state['status'] ?? '') !== 'running' || abs(time() - ($state['timestamp'] ?? 0)) > 15) {
    http_response_code(503);
    exit('unavailable');
}
echo 'ok';
