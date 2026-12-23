<?php

$accountEmail = require(__DIR__."/../../init.php");


$statsDB = \ImapCleaner\Commands\ContinuousCleaner\StatsDB\Factory::create($accountEmail);

$valuesOfToday = $statsDB->getValuesOfDay(new DateTimeImmutable());

//load data from the last 7 days
$lastSevenDaysData = [$valuesOfToday];

$endDate = new DateTime();
$startDate = new DateTime();
$startDate->sub(new DateInterval("P6D")); //we only need 6 days because we already have the data of today

$interval = new DateInterval('P1D');
$dateRange = new DatePeriod(DateTimeImmutable::createFromMutable($startDate), $interval, $endDate);

foreach ($dateRange as $date) {
    //echo $date->format('Y-m-d') . " - ";
    $lastSevenDaysData[] = $statsDB->getValuesOfDay($date);
}

//load data from the last 30 days
//we only load the remaining 23 days and start with the 7 days we already have
$lastThirtyDaysData = $lastSevenDaysData;
$endDate = clone $startDate;
$startDate = new DateTime();
$startDate->sub(new DateInterval('P29D'));
$dateRange = new DatePeriod(DateTimeImmutable::createFromMutable($startDate), $interval, $endDate);

foreach ($dateRange as $date) {
    //echo $date->format('Y-m-d') . " - ";
    $lastThirtyDaysData[] = $statsDB->getValuesOfDay($date);
}

$frontendData = [
    "today" => [$valuesOfToday["mails_blacklisted"],$valuesOfToday["mails_graylisted"],$valuesOfToday["mails_unknown"],$valuesOfToday["mails_whitelisted"]],
    "lastSevenDays" => [
        array_sum(array_column($lastSevenDaysData, 'mails_blacklisted')),
        array_sum(array_column($lastSevenDaysData, 'mails_graylisted')),
        array_sum(array_column($lastSevenDaysData, 'mails_unknown')),
        array_sum(array_column($lastSevenDaysData, 'mails_whitelisted'))
    ],"lastThirtyDays" => [
        array_sum(array_column($lastThirtyDaysData, 'mails_blacklisted')),
        array_sum(array_column($lastThirtyDaysData, 'mails_graylisted')),
        array_sum(array_column($lastThirtyDaysData, 'mails_unknown')),
        array_sum(array_column($lastThirtyDaysData, 'mails_whitelisted'))
    ]
];

echo json_encode($frontendData);
