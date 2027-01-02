<?php

namespace ImapCleaner\Storage;

use PDO;
use Pdo\Sqlite;
use RuntimeException;

final class SqliteStore
{
    private const APPLICATION_ID = 0x494D4150;
    private const VERSION = 15;

    private function __construct(private Sqlite $pdo)
    {
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000');
    }

    public static function path(): string
    {
        $path = getenv('IMAP_CLEANER_DB') ?: 'data/cleaner.sqlite';
        return str_starts_with($path, '/') ? $path : dirname(__DIR__, 2).'/'.$path;
    }

    public static function open(?string $path = null): self
    {
        $path ??= self::path();
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0700, true)) {
            throw new RuntimeException('Cannot create database directory');
        }
        $db = new self(new Sqlite('sqlite:'.$path));
        // Opening an up-to-date database must not compete with the worker for a write lock.
        if ($db->version() === self::VERSION) {
            return $db;
        }
        $db->transaction(function () use ($db) {
            $version = $db->version();
            for ($n = $version + 1; $n <= self::VERSION; $n++) {
                $files = glob(sprintf('%s/resources/migrations/%03d_*.sql', dirname(__DIR__, 2), $n));
                if (count($files) !== 1 || !($sql = file_get_contents($files[0]))) {
                    throw new RuntimeException("Missing or ambiguous migration $n");
                }
                $db->pdo->exec($sql);
                $db->pdo->exec('PRAGMA application_id = '.self::APPLICATION_ID);
                $db->pdo->exec("PRAGMA user_version = $n");
            }
        });
        return $db;
    }

    private function version(): int
    {
        $version = (int) $this->query('PRAGMA user_version')->fetchColumn();
        $id = (int) $this->query('PRAGMA application_id')->fetchColumn();
        if ($version === 0 && !$id && !$this->query('SELECT COUNT(*) FROM sqlite_master')->fetchColumn()) {
            return 0;
        }
        if ($id !== self::APPLICATION_ID || $version < 1 || $version > self::VERSION) {
            throw new RuntimeException('Unknown database or unsupported schema version');
        }
        return $version;
    }

    public static function read(?string $path = null, bool $snapshot = false): self
    {
        $path ??= self::path();
        $db = new self(new Sqlite('sqlite:'.$path, null, null, [Sqlite::ATTR_OPEN_FLAGS => Sqlite::OPEN_READONLY]));
        $version = $db->version();
        if (!$version || (!$snapshot && $version !== self::VERSION)) {
            throw new RuntimeException('Run storage:import to initialize or upgrade the database');
        }
        return $db;
    }

    public static function isBusy(\PDOException $error): bool
    {
        return in_array(((int) ($error->errorInfo[1] ?? 0)) & 0xff, [5, 6], true);
    }

    public function query(string $sql, array $params = []): \PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    public function transaction(callable $work): mixed
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $result = $work();
            $this->pdo->exec('COMMIT');
            return $result;
        } catch (\Throwable $error) {
            $this->pdo->exec('ROLLBACK');
            throw $error;
        }
    }

    /** VACUUM INTO creates a consistent snapshot, including committed journal contents. */
    public function snapshot(string $destination): void
    {
        if ($this->query('PRAGMA integrity_check')->fetchColumn() !== 'ok' || $this->query('PRAGMA foreign_key_check')->fetch()) {
            throw new RuntimeException('Database integrity check failed');
        }
        $directory = dirname($destination);
        if (!is_dir($directory) || file_exists($destination) || is_link($destination)) {
            throw new RuntimeException('Choose a new file in an existing directory');
        }
        $temp = tempnam($directory, '.snapshot-');
        if (!$temp) {
            throw new RuntimeException('Cannot create snapshot');
        }
        try {
            $this->query('VACUUM INTO ?', [$temp]);
            $copy = self::read($temp, snapshot: true);
            if ($copy->query('PRAGMA integrity_check')->fetchColumn() !== 'ok' || !link($temp, $destination)) {
                throw new RuntimeException('Cannot publish snapshot');
            }
        } finally {
            unlink($temp);
        }
    }
}
