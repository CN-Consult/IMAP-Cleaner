<?php

namespace ImapCleaner\Storage;

use ImapCleaner\Statistics\Database;
use InvalidArgumentException;
use LogicException;

final readonly class StatisticsTransfer
{
    public function __construct(private SqliteStore $db, private int $account)
    {
    }

    /** The original month remains the source key, even when its dates are corrected. */
    private function parse(array $files, bool $correct): array
    {
        if (!$files || count($files) > 240) {
            throw new InvalidArgumentException('Choose between 1 and 240 monthly files.');
        }
        $months = [];
        foreach ($files as $file) {
            if (!preg_match('/^(\d{4}-(?:0[1-9]|1[0-2]))\.json$/D', $file['name'] ?? '', $match)) {
                throw new InvalidArgumentException('Expected monthly files named YYYY-MM.json.');
            }
            $month = $match[1];
            if (isset($months[$month])) {
                throw new InvalidArgumentException("Select $month only once.");
            }
            try {
                $data = json_decode($file['text'] ?? '', true, 12, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new InvalidArgumentException("Invalid JSON in $month.json.");
            }
            if (($data['month'] ?? null) !== $month || !array_key_exists('days', $data) || !is_array($data['days'] ?? [])) {
                throw new InvalidArgumentException("Invalid month or days in $month.json.");
            }
            $year = (int) substr($month, 0, 4);
            $suspect = $year < 100;
            $target = $correct && $suspect ? '20'.substr($month, 2) : $month;
            $days = [];
            $totals = array_fill_keys(Database::METRICS, 0);
            $monthly = !$data['days'];
            foreach ($data['days'] ?: [$month => $data['sums'] ?? []] as $day => $values) {
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
                if (!$monthly && (!$date || $date->format('Y-m-d') !== $day || $date->format('Y-m') !== $month)) {
                    throw new InvalidArgumentException("Invalid day in $month.json.");
                }
                if (!is_array($values) || !array_intersect_key($values, $totals)) {
                    throw new InvalidArgumentException("Missing counters in $month.json.");
                }
                foreach (Database::METRICS as $metric) {
                    $amount = $values[$metric] ?? 0;
                    if (!is_int($amount) || $amount < 0 || $amount > 2147483647) {
                        throw new InvalidArgumentException("Invalid counter in $month.json.");
                    }
                    $totals[$metric] += $amount;
                }
                $ids = $values['mails_whitelisted_values'] ?? [];
                if (!is_array($ids)) {
                    throw new InvalidArgumentException("Invalid identifiers in $month.json.");
                }
                foreach ($ids as $key => $value) {
                    if (!preg_match('/^[0-9a-f]{32}$/D', (string) $key) || $value !== 1) {
                        throw new InvalidArgumentException("Invalid identifier in $month.json.");
                    }
                }
                $days[$target.substr($day, 7)] = array_intersect_key($values, $totals) + ['mails_whitelisted_values' => $ids];
            }
            $mismatch = false;
            foreach ($totals as $metric => $total) {
                if (isset($data['sums'][$metric]) && $data['sums'][$metric] !== $total) {
                    $mismatch = true;
                }
            }
            $months[$month] = compact('days', 'totals', 'target', 'suspect', 'monthly', 'mismatch');
        }
        ksort($months);
        return $months;
    }

    public function transfer(array $files, bool $correct, ?string $revision = null): array
    {
        $months = $this->parse($files, $correct);
        $run = function () use ($months, $correct, $revision) {
            $existing = $this->db->query(
                "SELECT DISTINCT source FROM statistics WHERE account_id=? AND source LIKE 'json:%' ORDER BY source",
                [$this->account]
            )->fetchAll(\PDO::FETCH_COLUMN);
            $token = hash('sha256', serialize([$this->account, $correct, $months, $existing]));
            if ($revision !== null && !hash_equals($token, $revision)) {
                throw new LogicException('Import changed. Preview the files again.');
            }
            $importer = new LegacyStatisticsImporter($this->db, $this->account);
            $rows = [];
            $totals = array_fill_keys(Database::METRICS, 0);
            $dates = [];
            $workerDays = array_flip($this->db->query(
                "SELECT DISTINCT day FROM statistics WHERE account_id=? AND source='worker'",
                [$this->account]
            )->fetchAll(\PDO::FETCH_COLUMN));
            $added = 0;
            foreach ($months as $month => $entry) {
                $source = 'json:'.$month.'.json';
                $skip = in_array($source, $existing, true) || !array_sum($entry['totals']);
                if (!$skip) {
                    $added++;
                    foreach ($entry['totals'] as $metric => $amount) {
                        $totals[$metric] += $amount;
                    }
                    $dates += array_fill_keys(array_keys($entry['days']), true);
                    if ($revision !== null) {
                        $importer->insertDays($source, $entry['days']);
                    }
                }
                $count = $entry['monthly'] ? 0 : count($entry['days']);
                unset($entry['days']);
                $rows[] = compact('month', 'skip', 'count') + $entry;
            }
            $overlap = count(array_intersect_key($dates, $workerDays));
            $keys = array_keys($dates);
            $range = $keys ? [min($keys), max($keys)] : [];
            return compact('token', 'rows', 'totals', 'range', 'added', 'overlap');
        };
        return $revision === null ? $run() : $this->db->transaction($run);
    }

    public function export(): void
    {
        $out = fopen('php://output', 'w');
        fputcsv($out, ['date', ...Database::METRICS], escape: '');
        $rows = $this->db->query(
            'SELECT day, metric, SUM(amount) AS amount FROM statistics WHERE account_id=? GROUP BY day,metric ORDER BY day',
            [$this->account]
        );
        $day = null;
        $totals = [];
        foreach ($rows as $row) {
            if ($day !== $row['day']) {
                if ($day !== null) {
                    fputcsv($out, [$day, ...array_values($totals)], escape: '');
                }
                $day = $row['day'];
                $totals = array_fill_keys(Database::METRICS, 0);
            }
            $totals[$row['metric']] = $row['amount'];
        }
        if ($day !== null) {
            fputcsv($out, [$day, ...array_values($totals)], escape: '');
        }
        fclose($out);
    }
}
