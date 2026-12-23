<?php

namespace ImapCleaner\Commands\ContinuousCleaner\StatsDB;

use DateTime;
use DateTimeImmutable;
use LogicException;

class Database
{
    /** @var string[] */
    private $valueNames;
    private $dataDir;
    /** @var MonthData[] */
    private $monthDatas;
    private $writeEveryNth;
    private $numIncrements = 0;

    /**
     * Constructs a new stats database
     * @param string $_dataDir The dataDir where the data should be loaded from / saved to
     * @param int $_writeEveryNth
     */
    public function __construct(string $_dataDir, int $_writeEveryNth = 1)
    {
        $this->dataDir = $_dataDir;
        $this->writeEveryNth = $_writeEveryNth;

    }

    /**
     * Defines a value that the stats-database should contain.
     * @param string $_valueName The name of the value.
     * @param string $_description The description of the value
     */
    public function defineValue(string $_valueName, string $_description)
    {
        $this->valueNames[$_valueName] = $_description;
    }

    /**
     * Increments the given \c $_valueName by amount \c $_amount on \c $_date
     * @param string $_valueName The name of the value that should be imcremented. Note: The value must be defined beforehand!
     * @param DateTimeImmutable $_date The date on which the value should be incremented.
     * @param int $_amount The amount to increment the value.
     */
    public function incrementValue(string $_valueName, DateTimeImmutable $_date, int $_amount = 1, $_uniqueValueIdentifier = null)
    {
        if (!is_dir($this->dataDir) && !mkdir($this->dataDir, 0755, true)) {
            throw new \RuntimeException('Cannot create stats directory');
        }
        $monthIndex = $_date->format("Y-m");
        $this->makeSureMonthExists($monthIndex);
        $this->monthDatas[$monthIndex]->incrementValue($_valueName, $_date, $_amount, $_uniqueValueIdentifier);
        $this->numIncrements++;
        $this->doSaveIfNecessary();
    }

    /**
     * Get the values of the given day.
     * @param DateTimeImmutable $_date The day to get the values for
     * @return array
     */
    public function getValuesOfDay(DateTimeImmutable $_date): array
    {
        $monthIndex = $_date->format("Y-m");
        $this->makeSureMonthExists($monthIndex);
        return $this->monthDatas[$monthIndex]->statsOfDay($_date);
    }

    /**
     * Gets the month data of the given month.
     * @param int $_year The year the month to get from.
     * @param string $_month The month of the year to get data from. Must have leading zero!
     * @return MonthData
     */
    public function getMonthData(int $_year, string $_month): MonthData
    {
        $monthIndex = $_year."-".$_month;
        $this->makeSureMonthExists($monthIndex);
        return $this->monthDatas[$monthIndex];
    }

    /**
     * Gets the month sums of the given month.
     * @param int $_year The year the month to get from.
     * @param string $_month The month of the year to get data from
     * @return array
     */
    public function getMonthSums(int $_year, string $_month): array
    {
        $monthIndex = $_year."-".$_month;
        $this->makeSureMonthExists($monthIndex);
        return $this->monthDatas[$monthIndex]->sums();

    }

    /**
     * Does saves all dirty months if the number of increments is more than the threshold
     * @return void
     */
    private function doSaveIfNecessary()
    {
        if ($this->numIncrements >= $this->writeEveryNth) {
            $this->numIncrements = 0;
            foreach ($this->monthDatas as $monthData) {
                if ($monthData->isDirty()) {
                    //if ($monthData->getMonth()=="2024-12") echo "Writing statsdb! ".var_dump($monthData)."\n";
                    $jsonData = json_encode($monthData);
                    if (strlen($jsonData) == 0) {
                        throw new \Exception("Stats data is empty!");
                    }
                    $saveFilename = $this->dataDir."/".$monthData->getMonth().".json";
                    $bytesWritten = file_put_contents($saveFilename.".tmp", $jsonData);
                    if ($bytesWritten !== strlen($jsonData) || !rename($saveFilename.".tmp", $saveFilename)) {
                        throw new \RuntimeException("Could not write StatsDB to disk. Disk full?");
                    }
                }
            }
        }
    }

    /**
     * Makes sure that the month of the given index is loaded or created empty.
     * @param string $_monthIndex The month-index in Y-m format.
     * @return void
     */
    private function makeSureMonthExists(string $_monthIndex)
    {
        if (!isset($this->monthDatas[$_monthIndex])) {
            $monthFilename = $this->dataDir . "/" . $_monthIndex . ".json";
            if (is_readable($monthFilename)) {
                $monthJson = json_decode(file_get_contents($monthFilename));
                if ($monthJson) {
                    $monthData = MonthData::createFromJSON($monthJson, array_keys($this->valueNames));
                } else {
                    $monthData = new MonthData($_monthIndex, array_keys($this->valueNames));
                }
            } else {
                $monthData = new MonthData($_monthIndex, array_keys($this->valueNames));
            }
            $this->monthDatas[$_monthIndex] = $monthData;
        }
    }
}
