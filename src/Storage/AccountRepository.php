<?php

namespace ImapCleaner\Storage;

use ImapCleaner\Worker\AccountConfiguration;

final readonly class AccountRepository
{
    public function __construct(private SqliteStore $db)
    {
    }

    public function lookup(AccountConfiguration $config): ?int
    {
        $id = $this->db->query(
            'SELECT id FROM accounts WHERE server=? AND port=? AND email=?',
            [$config->server, $config->imapPort, $config->emailAddress]
        )->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public function initialize(AccountConfiguration $config, bool $forceImport = false, ?string $statsRoot = null): int
    {
        return $this->db->transaction(function () use ($config, $forceImport, $statsRoot) {
            $this->db->query(
                'INSERT INTO accounts(server,port,email,name) VALUES(?,?,?,?)
                 ON CONFLICT(server,port,email) DO UPDATE SET name=excluded.name',
                [$config->server, $config->imapPort, $config->emailAddress, $config->accountName]
            );
            $id = $this->lookup($config);
            if ($forceImport || !$this->db->query('SELECT imported_at FROM accounts WHERE id=?', [$id])->fetchColumn()) {
                $rules = new SqliteRuleRepository($this->db, $id);
                $files = new FileRuleRepository($config->whitelistDirectory, $config->graylistDirectory, $config->blacklistDirectory);
                foreach ($files->entries() as [$rule, $name, $source]) {
                    $rules->import($rule, $name, $source);
                }
                $importer = new LegacyStatisticsImporter($this->db, $id);
                $importer->load($statsRoot ?? dirname(__DIR__, 2).'/data/statsDB', $config->emailAddress);
                $this->db->query('UPDATE accounts SET imported_at=CURRENT_TIMESTAMP WHERE id=?', [$id]);
            }
            return $id;
        });
    }
}
