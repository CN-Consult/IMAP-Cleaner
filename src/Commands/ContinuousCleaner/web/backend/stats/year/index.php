<?php

$statsDB = require(__DIR__."/../../init.php");

$year = filter_var($_GET['year'] ?? null, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 10, 'max_range' => 9999],
]);
if (!$year) {
    http_response_code(400);
    exit;
}
header('Content-Type: application/json');

$months = ["01","02","03","04","05","06","07","08","09","10","11","12"];
$monthNames = ["Jan","Feb","Mar","Apr","May","Jun","Jul","Aug","Sept","Oct","Nov","Dec"];

$frontendData = [
    "labels" => [],
    "mails_blacklisted" => [],
    "mails_graylisted" => [],
    "mails_unknown" => [],
    "mails_whitelisted" => []
];

foreach ($months as $index => $month) {
    $monthSums = $statsDB->getMonthSums((int) $year, $month);
    foreach ($frontendData as $key => $data) {
        if ($key == "labels") {
            $frontendData[$key][] = $monthNames[$index];
        } else {
            $frontendData[$key][] = $monthSums[$key];
        }
    }
}

$annual = array_fill_keys(array_keys($frontendData), []);
foreach ($statsDB->annualTotals($year) as $label => $values) {
    foreach ($annual as $key => $_) {
        $annual[$key][] = $key === 'labels' ? $label : ($values[$key] ?? null);
    }
}
$frontendData['annual'] = $annual;
echo json_encode($frontendData);
