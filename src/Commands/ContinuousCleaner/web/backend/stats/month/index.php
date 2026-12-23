<?php

$accountEmail = require(__DIR__."/../../init.php");


//month is in format 2023-10 for october 2023
if (!isset($_GET["month"])) {
    die("Parameter month missing!");
}
$month = $_GET["month"];


$statsDB = \ImapCleaner\Commands\ContinuousCleaner\StatsDB\Factory::create($accountEmail);

$endDate = new DateTime();
$startDate = DateTime::createFromFormat("Y-m-d", "$month-01");
//$startDate->sub(new DateInterval("P30D")); //we only need 6 days because we already have the data of today
$endDate = DateTime::createFromFormat("Y-m-d", $startDate->format("Y-m-t"));
$endDate->add(new DateInterval('P1D'));
//var_dump($startDate);
//var_dump($endDate);

$interval = new DateInterval('P1D');
$dateRange = new DatePeriod(DateTimeImmutable::createFromMutable($startDate), $interval, $endDate);


$frontendData = [
    "labels" => [],
    "mails_blacklisted" => [],
    "mails_graylisted" => [],
    "mails_unknown" => [],
    "mails_whitelisted" => []
];


foreach ($dateRange as $date) {
    $dayValues = $statsDB->getValuesOfDay($date);
    foreach ($frontendData as $key => $data) {
        if ($key == "labels") {
            $frontendData[$key][] = $date->format("j");
        } else {
            $frontendData[$key][] = $dayValues[$key];
        }
    }
}

$frontendData["monthName"] = $startDate->format("F Y");

echo json_encode($frontendData);
