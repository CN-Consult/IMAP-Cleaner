<?php

$statsDB = require __DIR__.'/../../init.php';
$today = new DateTimeImmutable();
$totals = [0, 0, 0, 0];
$metrics = ['mails_blacklisted', 'mails_graylisted', 'mails_unknown', 'mails_whitelisted'];
$windows = [1 => 'today', 7 => 'lastSevenDays', 30 => 'lastThirtyDays'];
$frontendData = [];
for ($i = 0; $i < 30; $i++) {
    $day = $statsDB->getValuesOfDay($today->modify("-$i days"));
    foreach ($metrics as $index => $metric) {
        $totals[$index] += $day[$metric];
    }
    if (isset($windows[$i + 1])) {
        $frontendData[$windows[$i + 1]] = $totals;
    }
}

echo json_encode($frontendData);
