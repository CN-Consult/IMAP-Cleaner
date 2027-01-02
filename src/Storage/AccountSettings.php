<?php

namespace ImapCleaner\Storage;

use ImapCleaner\Imap\ImapServer;
use ImapCleaner\Worker\AccountConfiguration;
use InvalidArgumentException;
use LogicException;

final readonly class AccountSettings
{
    public function __construct(private SqliteStore $db)
    {
    }

    public function listing(): array
    {
        return $this->db->query(
            "SELECT a.id,a.name,a.email,a.server,a.port,s.mailbox,s.review,s.spam,s.gray,s.interval_seconds,s.mode,s.revision,s.scope,s.scan_days,s.scan_date
             FROM accounts a JOIN account_settings s ON a.id=s.account_id WHERE mode!='removed' ORDER BY a.id"
        )->fetchAll();
    }

    private function current(array $input): array
    {
        $row = $this->db->query(
            "SELECT a.*,s.* FROM accounts a JOIN account_settings s ON s.account_id=a.id WHERE a.id=? AND mode!='removed'",
            [$input['id'] ?? 0]
        )->fetch();
        if (!$row || $row['revision'] !== ($input['revision'] ?? null)) {
            throw new LogicException('Account changed. Refresh and try again.');
        }
        return $row;
    }

    private static function identity(array $row): string
    {
        return json_encode([$row['id'], $row['server'], $row['port'], $row['email']], JSON_THROW_ON_ERROR);
    }

    public function configuration(int $id, string $revision): array
    {
        $row = $this->current(compact('id', 'revision'));
        if (!in_array($row['mode'], ['active','dry'], true)) {
            throw new LogicException('Account is paused');
        }
        $password = AccountVault::unlock($this->db)->open($row['secret'], self::identity($row));
        $config = new AccountConfiguration(
            $row['email'],
            $row['server'],
            $password,
            $row['name'],
            $row['mailbox'],
            '',
            '',
            '',
            $row['spam'],
            $row['review'],
            $row['gray'],
            $row['port']
        );
        return [$config, $row['interval_seconds'], $row['mode'] === 'dry'];
    }

    private static function text(array $input, string $field): string
    {
        $value = trim($input[$field] ?? '');
        if ($value === '' || strlen($value) > 512 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new InvalidArgumentException("Invalid $field.");
        }
        return $value;
    }

    private static function number(array $input, string $field, int $min, int $max): int
    {
        $value = filter_var($input[$field] ?? null, FILTER_VALIDATE_INT);
        if ($value === false || $value < $min || $value > $max) {
            throw new InvalidArgumentException("Choose $field between $min and $max.");
        }
        return $value;
    }

    private function connection(#[\SensitiveParameter] array $input, AccountVault $vault): array
    {
        // Never forward an existing password to a different endpoint.
        if (isset($input['id'])) {
            $row = $this->current($input);
            $server = $row['server'];
            $port = $row['port'];
            $email = $row['email'];
        } else {
            $server = strtolower(self::text($input, 'server'));
            $port = self::number($input, 'port', 1, 65535);
            $email = self::text($input, 'email');
        }
        if (!filter_var($server, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Enter a valid server hostname and email address.');
        }
        $password = $input['password'] ?? '';
        if ($password === '' && isset($row)) {
            $password = $vault->open($row['secret'], self::identity($row));
        }
        if (!is_string($password) || $password === '' || strlen($password) > 4096 || preg_match('/[\r\n\x00]/', $password)) {
            throw new InvalidArgumentException('Enter an IMAP password.');
        }
        return [$server, $port, $email, $password];
    }

    public function testConnection(#[\SensitiveParameter] array $input, AccountVault $vault): array
    {
        $server = new ImapServer(...$this->connection($input, $vault));
        imap_timeout(IMAP_OPENTIMEOUT, 6);
        imap_timeout(IMAP_READTIMEOUT, 6);
        try {
            $folders = array_map('strval', array_keys(iterator_to_array($server->folders(false))));
            $session = $server->open('INBOX', true);
            try {
                return ['folders' => $folders, 'capabilities' => $session->transferCapabilities()];
            } finally {
                $session->disconnect();
            }
        } finally {
            imap_errors();
            imap_alerts();
        }
    }

    public function change(#[\SensitiveParameter] array $input, AccountVault $vault): int
    {
        return $this->db->transaction(function () use ($input, $vault) {
            $revision = bin2hex(random_bytes(16));
            $action = $input['action'] ?? '';
            $old = isset($input['id']) ? $this->current($input) : null;
            if ($action === 'mode' && $old) {
                $mode = $input['mode'] ?? '';
                if (!in_array($mode, ['paused','active','dry'], true)) {
                    throw new InvalidArgumentException('Invalid worker mode.');
                }
                $this->db->query('UPDATE account_settings SET mode=?,revision=? WHERE account_id=?', [$mode, $revision, $old['id']]);
                return $old['id'];
            }
            if ($old && $old['mode'] !== 'paused') {
                throw new LogicException('Pause the account first.');
            }
            if ($action === 'remove' && $old) {
                $this->db->query('DELETE FROM scan_cache WHERE account_id=?', [$old['id']]);
                $this->db->query("UPDATE account_settings SET mode='removed',secret=NULL,revision=? WHERE account_id=?", [$revision, $old['id']]);
                return $old['id'];
            }
            if ($action !== 'save') {
                throw new InvalidArgumentException('Unknown action.');
            }
            [$server, $port, $email, $password] = $this->connection($input, $vault);
            $name = self::text($input, 'name');
            $interval = self::number($input, 'interval_seconds', 10, 86400);
            $scope = $input['scope'] ?? $old['scope'] ?? 'all';
            if (!in_array($scope, ['all','days','since','new'], true)) {
                throw new InvalidArgumentException('Invalid scan scope.');
            }
            $days = $scope === 'days' ? self::number($input, 'scan_days', 1, 36500) : null;
            $date = $scope === 'since' ? self::text($input, 'scan_date') : null;
            if ($date !== null && (!preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', $date)
                || \DateTimeImmutable::createFromFormat('!Y-m-d', $date)?->format('Y-m-d') !== $date)) {
                throw new InvalidArgumentException('Choose a valid start date.');
            }
            $folders = [];
            foreach (['mailbox','review','spam','gray'] as $field) {
                $folders[] = self::text($input, $field);
            }
            if (count(array_unique(array_map('strtolower', $folders))) !== 4) {
                throw new InvalidArgumentException('Choose four distinct folders.');
            }
            $existing = $this->db->query(
                'SELECT a.*,s.mode FROM accounts a LEFT JOIN account_settings s ON s.account_id=a.id
                 WHERE a.server=? AND a.port=? AND lower(a.email)=lower(?)',
                [$server, $port, $email]
            )->fetch();
            if (!$old && $existing && $existing['mode'] !== null && $existing['mode'] !== 'removed') {
                throw new LogicException('This mailbox already exists.');
            }
            if ($existing) {
                $id = $existing['id'];
                $this->db->query('UPDATE accounts SET name=?,imported_at=COALESCE(imported_at,CURRENT_TIMESTAMP) WHERE id=?', [$name, $id]);
                if ($existing['email'] !== $email || $existing['server'] !== $server) {
                    throw new LogicException('Use the original spelling of the mailbox identity.');
                }
                if ($this->db->query("SELECT 1 FROM reviews r JOIN messages m ON m.id=r.message_id
                    WHERE m.account_id=? AND m.folder!=? AND (r.decision IS NULL OR EXISTS
                    (SELECT 1 FROM actions WHERE review_id=r.id AND state!='done'))", [$id, $folders[1]])->fetchColumn()) {
                    throw new LogicException('Finish pending reviews and moves before changing quarantine.');
                }
            } else {
                $this->db->query('INSERT INTO accounts(server,port,email,name,imported_at) VALUES(?,?,?,?,CURRENT_TIMESTAMP)', [$server, $port, $email, $name]);
                $id = (int) $this->db->query('SELECT last_insert_rowid()')->fetchColumn();
            }
            $secret = $vault->seal($password, self::identity(compact('id', 'server', 'port', 'email')));
            $this->db->query(
                "INSERT INTO account_settings(account_id,secret,mailbox,review,spam,gray,interval_seconds,mode,revision)
                 VALUES(?,?,?,?,?,?,?,'paused',?) ON CONFLICT(account_id) DO UPDATE SET secret=excluded.secret,
                 mailbox=excluded.mailbox,review=excluded.review,spam=excluded.spam,gray=excluded.gray,
                 interval_seconds=excluded.interval_seconds,mode='paused',revision=excluded.revision",
                [$id, $secret, ...$folders, $interval, $revision]
            );
            $keepStart = empty($input['reset_start']) && $scope === 'new' && ($old['scope'] ?? null) === 'new' && $old['mailbox'] === $folders[0];
            $this->db->query(
                'UPDATE account_settings SET scope=?,scan_days=?,scan_date=?,start_validity=?,start_uid=? WHERE account_id=?',
                [$scope, $days, $date, $keepStart ? $old['start_validity'] : null, $keepStart ? $old['start_uid'] : null, $id]
            );
            return $id;
        });
    }
}
