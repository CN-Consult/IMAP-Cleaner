<?php

namespace ImapCleaner\Storage;

use ImapCleaner\Statistics\Database;
use RuntimeException;

final readonly class LegacyStatisticsImporter
{
    public function __construct(private SqliteStore $db, private int $account)
    {
    }

    public function load(string $root, string $email): void
    {
        if (basename($email) !== $email || in_array($email, ['', '.', '..'], true)) {
            throw new RuntimeException('Invalid account path');
        }
        $directory = "$root/$email";
        if (!is_dir($directory)) {
            return;
        }
        foreach (new \DirectoryIterator($directory) as $file) {
            if (!$file->isFile() || !preg_match('/^([0-9]{4}-(?:0[1-9]|1[0-2]))\.json$/D', $file->getFilename(), $match)) {
                continue;
            }
            $data = json_decode(file_get_contents($file->getPathname()), true, flags: JSON_THROW_ON_ERROR);
            $month = $match[1];
            if (($data['month'] ?? null) !== $month || !array_key_exists('days', $data) || !is_array($data['days'] ?? [])) {
                throw new RuntimeException("Invalid statistics for $month");
            }
            $source = 'json:'.$match[0];
            $this->db->query('DELETE FROM statistics WHERE account_id=? AND source=?', [$this->account, $source]);
            $this->db->query('DELETE FROM legacy_identifiers WHERE account_id=? AND day LIKE ?', [$this->account, $month.'-%']);
            foreach ($data['days'] ?? [] as $day => $values) {
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
                if (!$date || $date->format('Y-m-d') !== $day || $date->format('Y-m') !== $month) {
                    throw new RuntimeException("Invalid statistics date in $month");
                }
            }
            $this->insertDays($source, $data['days'] ?: [$month => $data['sums'] ?? []]);
        }
    }

    /** The caller validates dates and owns the import transaction. */
    public function insertDays(string $source, array $days): void
    {
        foreach ($days as $day => $values) {
            $this->save($source, $day, $values);
            foreach (array_keys($values['mails_whitelisted_values'] ?? []) as $identifier) {
                $this->db->query(
                    'INSERT INTO legacy_identifiers(account_id,day,identifier) VALUES(?,?,?) ON CONFLICT DO NOTHING',
                    [$this->account, $day, $identifier]
                );
            }
        }
    }

    private function save(string $source, string $day, array $values): void
    {
        foreach (Database::METRICS as $metric) {
            $amount = $values[$metric] ?? 0;
            if (!is_int($amount) || $amount < 0) {
                throw new RuntimeException("Invalid $metric for $day");
            }
            if ($amount > 0) {
                $this->db->query(
                    'INSERT INTO statistics(account_id,day,metric,source,amount) VALUES(?,?,?,?,?)',
                    [$this->account, $day, $metric, $source, $amount]
                );
            }
        }
    }
}
