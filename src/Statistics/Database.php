<?php

namespace ImapCleaner\Statistics;

use DateTimeImmutable;
use ImapCleaner\Storage\ActivityLog;
use ImapCleaner\Classification\Rule;
use ImapCleaner\Storage\SqliteRuleRepository;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Mail\Message;
use ImapCleaner\Storage\MessageRepository;
use ImapCleaner\Storage\SqliteStore;

class Database
{
    public const METRICS = ['mails_whitelisted', 'mails_graylisted', 'mails_blacklisted', 'mails_unknown', 'mails_processed'];

    public function __construct(private SqliteStore $db, private int $account)
    {
    }

    public function record(string $folder, int $validity, int $uid, ?Message $mail, Verdict $verdict, ?string $target, ?Rule $rule = null, ?string $choice = null, bool $once = false, ?int $run = null): void
    {
        $this->db->transaction(function () use ($folder, $validity, $uid, $mail, $verdict, $target, $rule, $choice, $once, $run) {
            $messages = new MessageRepository($this->db, $this->account);
            $id = $messages->remember($folder, $validity, $uid, $mail, review: false);
            if (!$messages->markProcessed($id, $verdict)) {
                return;
            }
            if ($mail) {
                // A new verdict for a previously anonymized UID starts a new retention period.
                $this->db->query(
                    'UPDATE messages SET sender=?,received_at=? WHERE id=? AND sender IS NULL',
                    [$mail->sender->value, $mail->date->format(DATE_ATOM), $id]
                );
            }
            $reason = match (true) {
                $run !== null => "MCP #$run · Spam once",
                $once => 'Web decision · '.$verdict->value.' once',
                $choice !== null => 'CLI decision · '.$choice,
                $rule !== null => 'Matched rule',
                !$mail => 'Missing or ambiguous sender',
                default => 'No matching rule',
            };
            (new ActivityLog($this->db, $this->account))->write('classification', $reason, $id, $verdict, $rule, $target);
            if ($rule) {
                (new SqliteRuleRepository($this->db, $this->account))->hit($rule);
            }
            $date = $mail?->date ?? new DateTimeImmutable();
            if ($mail && $verdict === Verdict::Allow && $this->db->query(
                'SELECT 1 FROM legacy_identifiers WHERE account_id=? AND day=? AND identifier=?',
                [$this->account, $date->format('Y-m-d'), $mail->uniqueIdentifier()]
            )->fetchColumn()) {
                return;
            }
            $key = $verdict === Verdict::Review ? 'mails_unknown' : 'mails_'.$verdict->value.'listed';
            $this->incrementValue($key, $date);
            $this->incrementValue('mails_processed', $date);
        });
    }

    public function incrementValue(string $metric, DateTimeImmutable $date, int $amount = 1): void
    {
        if (!in_array($metric, self::METRICS, true)) {
            throw new \InvalidArgumentException('Unknown metric');
        }
        $this->db->query(
            "INSERT INTO statistics(account_id,day,metric,source,amount) VALUES(?,?,?,'worker',?)
             ON CONFLICT(account_id,day,metric,source) DO UPDATE SET amount=amount+excluded.amount",
            [$this->account, $date->format('Y-m-d'), $metric, $amount]
        );
    }

    public function getValuesOfDay(DateTimeImmutable $date): array
    {
        return $this->totals($date->format('Y-m-d'));
    }

    public function getMonthSums(int $year, string $month): array
    {
        return $this->totals(sprintf('%04d-%02d', $year, $month));
    }

    public function annualTotals(int $through): array
    {
        $years = array_fill_keys(range($through - 9, $through), null);
        $rows = $this->db->query(
            'SELECT substr(day,1,4) AS year, metric, SUM(amount) AS total
             FROM statistics WHERE account_id=? AND day>=? AND day<?
             GROUP BY year, metric',
            [$this->account, sprintf('%04d-', $through - 9), sprintf('%04d~', $through)]
        );
        foreach ($rows as $row) {
            $year = (int) $row['year'];
            $years[$year] ??= array_fill_keys(self::METRICS, 0);
            $years[$year][$row['metric']] = (int) $row['total'];
        }
        return $years;
    }

    private function totals(string $prefix): array
    {
        $result = array_fill_keys(self::METRICS, 0);
        foreach ($this->db->query(
            'SELECT metric,SUM(amount) AS total FROM statistics WHERE account_id=? AND day>=? AND day<? GROUP BY metric',
            [$this->account, $prefix, $prefix.'~']
        ) as $row) {
            $result[$row['metric']] = (int) $row['total'];
        }
        return $result;
    }
}
