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
        $rows = $this->db->query(
            "SELECT a.id,a.name,a.email,s.mode, (SELECT permissions FROM mcp_grants WHERE key_id=? AND account_id=a.id) AS permissions FROM accounts a JOIN account_settings s ON s.account_id=a.id
             WHERE s.mode!='removed' AND (? IS NULL OR a.id IN (SELECT account_id FROM mcp_grants WHERE key_id=?))
             ORDER BY a.id",
            [$key, $key, $key]
        )->fetchAll();
        foreach ($rows as &$row) {
            $row['permissions'] = json_decode($row['permissions'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        }
        return $rows;
    }

    public function settings(): array
    {
        $keys = $this->db->query('SELECT id,name,created_at,last_used FROM mcp_keys ORDER BY id DESC')->fetchAll();
        foreach ($keys as &$key) {
            $grants = $this->accounts($key['id']);
            $key['accounts'] = array_column($grants, 'id');
            $key['permissions'] = array_column($grants, 'permissions', 'id');
            $key['revision'] = hash('sha256', serialize([$key['name'], $key['permissions']]));
        }
        return ['enabled' => $this->enabled(), 'accounts' => $this->accounts(), 'keys' => $keys];
    }

    public function reservations(int $key, int $account): array
    {
        return $this->db->query(
            'SELECT r.id AS run_id,r.mode,r.created_at,r.expires_at AS expires_utc,r.reserved,COUNT(*) AS remaining
             FROM mcp_runs r JOIN current_triage t ON t.run_id=r.id AND t.account_id=r.account_id
             WHERE r.key_id=? AND r.account_id=? AND r.expires_at>CURRENT_TIMESTAMP AND r.disabled_at IS NULL
             GROUP BY r.id ORDER BY r.id',
            [$key, $account]
        )->fetchAll();
    }

    /** Expire only the lease. Manual decisions and rule ownership survive. */
    public function release(int $key, int $account, int $run): array
    {
        return $this->db->transaction(function () use ($key, $account, $run) {
            $grant = array_find($this->accounts($key), static fn ($row) => $row['id'] === $account);
            $lease = array_find($this->reservations($key, $account), static fn ($row) => $row['run_id'] === $run);
            if (!$this->enabled() || !$grant || !$grant['permissions'] || $grant['mode'] === 'paused' || !$lease
                || !$this->db->query(
                    'UPDATE mcp_runs SET expires_at=CURRENT_TIMESTAMP WHERE id=? AND key_id=? AND account_id=?
                     AND expires_at>CURRENT_TIMESTAMP AND disabled_at IS NULL',
                    [$run, $key, $account]
                )->rowCount()) {
                throw new TriageException('Reservation unavailable or expired.');
            }
            return ['run_id' => $run, 'released' => $lease['remaining']];
        });
    }

    public function runs(int $before = 0): array
    {
        $runs = $this->db->query(
            'SELECT r.*,a.name AS account FROM mcp_runs r JOIN accounts a ON a.id=r.account_id
             WHERE r.id<? ORDER BY r.id DESC LIMIT 20',
            [$before ?: PHP_INT_MAX]
        )->fetchAll();
        foreach ($runs as &$run) {
            $run['decisions'] = $this->db->query(
                'SELECT message,reason,pattern,verdict,rule_id,spam_once FROM mcp_decisions WHERE run_id=? ORDER BY rowid',
                [$run['id']]
            )->fetchAll();
        }
        return $runs;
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
            if ($action === 'disable_run' && is_int($input['id'] ?? null)) {
                $id = $input['id'];
                $this->db->query('UPDATE rules SET enabled=0 WHERE id IN (SELECT rule_id FROM mcp_decisions WHERE run_id=?)', [$id]);
                $this->db->query('UPDATE mcp_runs SET disabled_at=CURRENT_TIMESTAMP WHERE id=? AND disabled_at IS NULL', [$id]);
                return [];
            }
            $name = trim($input['name'] ?? '');
            $ids = $input['accounts'] ?? [];
            if (!in_array($action, ['create', 'edit'], true) || $name === '' || mb_strlen($name) > 60 || !is_array($ids) || !$ids) {
                throw new InvalidArgumentException('Enter a key name and select at least one account.');
            }
            $allowed = array_column($this->accounts(), 'id');
            if ($action === 'edit') {
                $key = $input['id'] ?? null;
                $current = array_find($this->settings()['keys'], static fn ($row) => $row['id'] === $key);
                if (!$current || $current['revision'] !== ($input['revision'] ?? null)) {
                    throw new \LogicException('Key changed or revoked. Reload before editing.');
                }
                $this->db->query('UPDATE mcp_keys SET name=? WHERE id=?', [$name, $key]);
                foreach ($current['permissions'] as $account => $previous) {
                    // Deleting a grant releases its leases. Keep unrelated reservations intact.
                    if (!in_array($account, $ids, true) || ($previous && empty($input['permissions'][$account]))) {
                        $this->db->query('DELETE FROM mcp_grants WHERE key_id=? AND account_id=?', [$key, $account]);
                    }
                }
            } else {
                $secret = 'imc_'.bin2hex(random_bytes(32));
                $this->db->query('INSERT INTO mcp_keys(name,digest) VALUES(?,?)', [$name, hash('sha256', $secret)]);
                $key = $this->db->query('SELECT last_insert_rowid()')->fetchColumn();
            }
            foreach ($ids as $id) {
                if (!in_array($id, $allowed, true)) {
                    throw new InvalidArgumentException('Unknown account.');
                }
                $permissions = $input['permissions'][$id] ?? [];
                if (!is_array($permissions) || !array_is_list($permissions)
                    || array_any($permissions, static fn ($value) => !is_string($value)
                        || !preg_match('/^(manual|spam_once|(white|gray|black):(sender|domain|wildcard|domain_glob|address_glob|broad))$/D', $value)
                        || (str_ends_with($value, ':broad') && !array_intersect($permissions, array_map(static fn ($type) => str_replace(':broad', ':'.$type, $value), ['wildcard','domain_glob','address_glob']))))) {
                    throw new InvalidArgumentException('Invalid permissions.');
                }
                $this->db->query(
                    'INSERT INTO mcp_grants(key_id,account_id,permissions) VALUES(?,?,?)
                     ON CONFLICT(key_id,account_id) DO UPDATE SET permissions=excluded.permissions',
                    [$key, $id, json_encode($permissions, JSON_THROW_ON_ERROR)]
                );
            }
            return isset($secret) ? ['secret' => $secret] : [];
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
