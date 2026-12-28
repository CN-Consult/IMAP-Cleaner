<?php

namespace ImapCleaner\Mcp;

use ImapCleaner\Storage\SqliteStore;
use InvalidArgumentException;

final readonly class Access
{
    public function __construct(private SqliteStore $db)
    {
    }

    public function enabled(): bool
    {
        return (bool) $this->db->query('SELECT enabled FROM mcp_settings WHERE id=1')->fetchColumn();
    }

    public function accounts(?int $key = null): array
    {
        return $this->db->query(
            "SELECT a.id,a.name,a.email,s.mode FROM accounts a JOIN account_settings s ON s.account_id=a.id
             WHERE s.mode!='removed' AND (? IS NULL OR a.id IN (SELECT account_id FROM mcp_grants WHERE key_id=?))
             ORDER BY a.id",
            [$key, $key]
        )->fetchAll();
    }

    public function settings(): array
    {
        $keys = $this->db->query('SELECT id,name,created_at,last_used FROM mcp_keys ORDER BY id DESC')->fetchAll();
        foreach ($keys as &$key) {
            $key['accounts'] = array_column($this->accounts($key['id']), 'id');
        }
        return ['enabled' => $this->enabled(), 'accounts' => $this->accounts(), 'keys' => $keys];
    }

    public function change(array $input): array
    {
        return $this->db->transaction(function () use ($input) {
            $action = $input['action'] ?? '';
            if ($action === 'toggle' && is_bool($input['enabled'] ?? null)) {
                $this->db->query('UPDATE mcp_settings SET enabled=? WHERE id=1', [(int) $input['enabled']]);
                return [];
            }
            if ($action === 'revoke' && is_int($input['id'] ?? null)) {
                $this->db->query('DELETE FROM mcp_keys WHERE id=?', [$input['id']]);
                return [];
            }
            $name = trim($input['name'] ?? '');
            $ids = $input['accounts'] ?? [];
            if ($action !== 'create' || $name === '' || mb_strlen($name) > 60 || !is_array($ids) || !$ids) {
                throw new InvalidArgumentException('Enter a key name and select at least one account.');
            }
            $allowed = array_column($this->accounts(), 'id');
            $secret = 'imc_'.bin2hex(random_bytes(32));
            $this->db->query('INSERT INTO mcp_keys(name,digest) VALUES(?,?)', [$name, hash('sha256', $secret)]);
            $key = $this->db->query('SELECT last_insert_rowid()')->fetchColumn();
            foreach ($ids as $id) {
                if (!in_array($id, $allowed, true)) {
                    throw new InvalidArgumentException('Unknown account.');
                }
                $this->db->query('INSERT OR IGNORE INTO mcp_grants VALUES(?,?)', [$key, $id]);
            }
            return ['secret' => $secret];
        });
    }

    public function authenticate(#[\SensitiveParameter] string $header): ?int
    {
        if (!preg_match('/^Bearer (imc_[a-f0-9]{64})$/D', $header, $match)) {
            return null;
        }
        $key = $this->db->query(
            'SELECT id FROM mcp_keys WHERE digest=? AND (SELECT enabled FROM mcp_settings WHERE id=1)',
            [hash('sha256', $match[1])]
        )->fetchColumn();
        return $key ?: null;
    }
}
