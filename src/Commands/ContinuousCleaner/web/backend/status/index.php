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
$health = static fn (array $status) => match (true) {
    $status['status'] === 'stopped' => 'not responding',
    $now - $status['timestamp'] > 10 => 'not responding',
    $status['status'] === 'paused' => 'paused',
    ($status['databaseBusy'] ?? false) || $status['status'] === 'locked' => 'warning',
    in_array($status['status'], ['reconnecting', 'retrying'], true) => 'warning',
    default => 'healthy',
};
$status['health'] = $health($status);
foreach ($status['workers'] ?? [] as $index => $worker) {
    $status['workers'][$index]['health'] = $status['health'] === 'not responding' ? 'not responding' : $health($worker);
    if (!in_array($status['workers'][$index]['health'], ['healthy','paused'], true) && $status['health'] === 'healthy') {
        $status['health'] = 'warning';
    }
}
echo json_encode($status, JSON_THROW_ON_ERROR);
