<?php

require __DIR__.'/../../../access.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
$path = __DIR__.'/../../../../../../data/status.json';
if (!is_file($path)) {
    http_response_code(503);
    echo '{}';
    exit;
}
$status = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
$now = time();
$status['serverTime'] = $now;
$status['health'] = match (true) {
    $status['status'] === 'stopped' => 'not responding',
    $now - $status['timestamp'] > 10 => 'not responding',
    in_array($status['status'], ['reconnecting', 'retrying'], true) => 'warning',
    default => 'healthy',
};
echo json_encode($status, JSON_THROW_ON_ERROR);
