<?php

use ImapCleaner\Storage\AccountSettings;
use ImapCleaner\Storage\AccountVault;
use ImapCleaner\Storage\SqliteStore;

require __DIR__.'/../../../access.php';
$root = dirname(__DIR__, 6);
require_once $root.'/vendor/autoload.php';
header('Content-Type: application/json');
ini_set('display_errors', '0');

function accountResponse(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    $status = json_decode(file_get_contents($root.'/data/status.json'), true, flags: JSON_THROW_ON_ERROR);
    if (!empty($status['managed']) && !is_file(SqliteStore::path())) {
        accountResponse(['error' => 'Initialize the database without --dryMode first.'], 503);
    }
    $managed = $status['managed'] ?? false;
    $locked = $status['locked'] ?? false;
    $writable = $managed && !$locked && !($status['dryRun'] ?? true);
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $items = $managed ? (new AccountSettings(SqliteStore::read()))->listing() : [];
        accountResponse(compact('items', 'managed', 'locked', 'writable') + ['workers' => $status['workers'] ?? []]);
    }
    if (!$writable) {
        accountResponse(['error' => 'Account settings are locked or read-only.'], 403);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/json') {
        accountResponse(['error' => 'Expected a JSON request.'], 400);
    }
    $input = json_decode(file_get_contents('php://input', false, null, 0, 16384), true, 5, JSON_THROW_ON_ERROR);
    $db = SqliteStore::open();
    $vault = AccountVault::unlock($db);
    $settings = new AccountSettings($db);
    if (($input['action'] ?? '') === 'test') {
        try {
            accountResponse($settings->testConnection($input, $vault));
        } catch (\ImapCleaner\Imap\ImapFailure $e) {
            error_log(\ImapCleaner\Worker\FailureLog::format('Account connection test', $e));
            accountResponse(['error' => $e->getMessage().'.'], 422);
        } catch (RuntimeException | ErrorException $e) {
            error_log(\ImapCleaner\Worker\FailureLog::format('Account connection test', $e));
            accountResponse(['error' => 'IMAP connection failed. Check host, TLS certificate and login.'], 422);
        }
    }
    accountResponse(['id' => $settings->change($input, $vault)]);
} catch (InvalidArgumentException $e) {
    accountResponse(['error' => $e->getMessage()], 422);
} catch (LogicException $e) {
    accountResponse(['error' => $e->getMessage()], 409);
} catch (JsonException | TypeError | ValueError $e) {
    accountResponse(['error' => 'Check account settings.'], 422);
} catch (Throwable $e) {
    error_log(\ImapCleaner\Worker\FailureLog::format('Account settings', $e));
    accountResponse(['error' => 'Settings unavailable. Check storage and the encryption password.'], 503);
}
