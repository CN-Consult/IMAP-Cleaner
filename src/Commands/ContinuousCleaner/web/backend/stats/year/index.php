<?php

$accountEmail = require(__DIR__."/../../init.php");


//month is in format 2023-10 for october 2023
if (!isset($_GET["year"])) {
    die("Parameter year missing!");
}
$year = $_GET["year"];


$statsDB = \ImapCleaner\Commands\ContinuousCleaner\StatsDB\Factory::create($accountEmail);

$months = ["01","ß2","03","04","05","06","07","08","09","10","11","12"];
$monthNames = ["Jan","Feb","Mar","Apr","May","Jun","Jul","Aug","Sept","Oct","Nov","Dec"];

$frontendData = [
    "labels" => [],
    "mails_blacklisted" => [],
    "mails_graylisted" => [],
    "mails_unknown" => [],
    "mails_whitelisted" => []
];


foreach ($months as $index => $month) {
    $montData = $statsDB->getMonthData($year, $month);
    $monthSums = $montData->sums();
    foreach ($frontendData as $key => $data) {
        if ($key == "labels") {
            $frontendData[$key][] = $monthNames[$index];
        } else {
            $frontendData[$key][] = $monthSums[$key];
        }
    }
}

echo json_encode($frontendData);
