<?php

namespace ImapCleaner\Commands\ContinuousCleaner;

use ImapCleaner\Storage\SqliteStore;

/** The signed-in administrator manages the accounts stored in this installation. */
final readonly class DashboardAccounts
{
    public array $accounts;
    public int $selected;

    public function __construct(SqliteStore $db, array $workers, mixed $requested)
    {
        $accounts = $db->query(
            'SELECT id,name,email,server,port,(SELECT mode FROM account_settings WHERE account_id=accounts.id) AS mode
             FROM accounts WHERE imported_at IS NOT NULL
             AND id NOT IN (SELECT account_id FROM account_settings WHERE secret IS NULL)
             ORDER BY name,email,id'
        )->fetchAll();
        $selected = $requested ?? $workers[0];
        $id = null;
        foreach ($accounts as $i => $account) {
            $accounts[$i]['worker'] = in_array($account['id'], $workers, true);
            if ($selected === $account['id'] || $selected === (string) $account['id']) {
                $id = $account['id'];
            }
        }
        if ($id === null) {
            throw new \OutOfBoundsException('Unknown account.');
        }
        $this->selected = $id;
        $this->accounts = $accounts;
    }

    public function metadata(): array
    {
        return ['accounts' => $this->accounts, 'account' => $this->selected];
    }
}
