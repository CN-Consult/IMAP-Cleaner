<?php

namespace ImapCleaner\Commands\ContinuousCleaner\StatsDB;

use DateTime;
use DateTimeImmutable;
use LogicException;
use JsonSerializable;
use stdClass;

class MonthData implements JsonSerializable
{
    private $month;
    private $sums;
    private $days;
    private $knownValues;
    private $zeroTemplate;
    /**
     * @var bool Tracks wether changes have been made to the values or not.
     */
    private $isDirty;

    /**
     * @param string $_month The month in the format Y-m (2023-11)
     * @param string[] $_knownValues The array of known values.
     */
    public function __construct($_month, array $_knownValues)
    {
        $this->month = $_month;
        $this->isDirty = false;
        $this->knownValues = $_knownValues;

        foreach ($_knownValues as $knownValue) {
            $this->zeroTemplate[$knownValue] = 0;
        }
        $this->sums = $this->zeroTemplate;
    }

    /**
     * Create a MonthData object from a json string.
     * It also makes sure that newly added values are added (as zero values) to the objects so that they can be used directly.
     * @param stdClass $_jsonData The json-data object containing month, sums-object and days array.
     * @param array $_knownValues The definition of the known values
     * @return MonthData The created MonthData object
     */
    public static function createFromJSON(stdClass $_jsonData, array $_knownValues): MonthData
    {
        if (!isset($_jsonData->month)) {
            throw new \RuntimeException("Month is missing from MonthData-JSON!");
        }
        if (!isset($_jsonData->sums)) {
            throw new \RuntimeException("Sums are missing from MonthData-JSON!");
        }
        if (!isset($_jsonData->days)) {
            throw new \RuntimeException("Days is missing from MonthData-JSON!");
        }

        $monthData = new MonthData($_jsonData->month, $_knownValues);
        $monthData->sums = $monthData->fillWithZeros((array)$_jsonData->sums);
        foreach ($_jsonData->days as $date => $dayData) {
            $monthData->days[$date] = $monthData->fillWithZeros((array)$dayData);
            //we must change all _value-objects to arrays, because we want to use them as an array
            foreach ($monthData->days[$date] as $key => $data) {
                if (str_ends_with($key, "_values")) {
                    $monthData->days[$date][$key] = (array) $data;
                }
            }
        }
        return $monthData;
    }

    /**
     * Helper method that makes sure that an array contains all known values, with the value zero.
     * @param array $_data The data-array that should be filled with zeros.
     * @return array
     */
    private function fillWithZeros(array $_data): array
    {
        return array_merge($this->zeroTemplate, $_data);
    }

    /**
     * Serializes the object to json so that it ca be persisted somewhere.
     * Note: When this is called, the dirty-flag is automatically reset, so if you call this, make sure to persist the data afterwards!
     * @return stdClass
     */
    public function jsonSerialize(): stdClass
    {
        $this->isDirty = false;
        $obj = new stdClass();
        $obj->month = $this->month;
        $obj->sums = $this->sums;
        $obj->days = $this->days;
        return $obj;
    }

    /**
     * Returns true if the data is dirty.
     * This means it needs to be saved. Use jsonSerialize() to get the data if it is dirty and save it somewhere.
     * @return bool
     */
    public function isDirty(): bool
    {
        return $this->isDirty;
    }

    /**
     * Returns the months sums.
     * @return array
     */
    public function sums(): array
    {
        return $this->sums;
    }

    /**
     * Returns the stats-values of the given day.
     * If there are no stat-values for this day, it will return an array with all values set to zero.
     * @param DateTimeImmutable $_date The date of which to retrieve the stats.
     * @return array
     */
    public function statsOfDay(DateTimeImmutable $_date): array
    {
        $dateKey = $_date->format("Y-m-d");
        return $this->days[$dateKey] ?? $this->zeroTemplate;
    }

    /**
     *
     * @throws LogicException if the passed $_valueName is not known
     */
    public function incrementValue(string $_valueName, DateTimeImmutable $_date, int $_amount = 1, ?string $_uniqueValueIdentifier = null)
    {
        if (!in_array($_valueName, $this->knownValues)) {
            throw new LogicException("Cannot increment unknown-value '$_valueName'! Known values are: ".implode(",", $this->knownValues));
        }

        $this->isDirty = true;
        $dateKey = $_date->format("Y-m-d");
        $this->days[$dateKey] ??= $this->zeroTemplate;

        if ($_uniqueValueIdentifier) { //we have a unique value identifier that we need to track and only increment the sum if, it is a new one
            if (!isset($this->days[$dateKey][$_valueName."_values"])) { //we get a first unique request for this month, we must fix the existing data!
                $this->days[$dateKey][$_valueName."_values"] = array();
                $this->sums[$_valueName] = 0;
                foreach ($this->days as $loopDateKey => $dayData) {
                    $dayData[$_valueName] = 0;
                }
            }
            if (!isset($this->days[$dateKey][$_valueName."_values"][$_uniqueValueIdentifier])) {  //we found a new one!
                $this->days[$dateKey][$_valueName."_values"][$_uniqueValueIdentifier] = 1;
                $this->days[$dateKey][$_valueName] += $_amount;
                $this->sums[$_valueName] += $_amount;
            }
        } else {
            $this->days[$dateKey][$_valueName] += $_amount;
            $this->sums[$_valueName] += $_amount;
        }

    }

    /**
     * Returns the month this belongs to in the format Y-m
     * @return string
     */
    public function getMonth(): string
    {
        return $this->month;
    }
}
