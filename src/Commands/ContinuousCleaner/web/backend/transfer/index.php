<?php

use ImapCleaner\Commands\ContinuousCleaner\DashboardAccounts;
use ImapCleaner\Storage\RuleManager;
use ImapCleaner\Storage\SqliteStore;
use ImapCleaner\Storage\StatisticsTransfer;

require __DIR__.'/../../../access.php';
$root = dirname(__DIR__, 6);
require_once $root.'/vendor/autoload.php';
header('Cache-Control: no-store');
header('Content-Type: application/json');

function transferResponse(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    $status = json_decode(file_get_contents($root.'/data/status.json'), true, flags: JSON_THROW_ON_ERROR);
    $workers = array_values(array_filter(array_column($status['accounts'], 'id')));
    if (!$workers) {
        transferResponse(['error' => 'No initialized account.'], 503);
    }
    $reader = SqliteStore::read();
    $accounts = new DashboardAccounts($reader, $workers, $_GET['account'] ?? null);
    $account = $accounts->selected;
    $writable = ($status['dryRun'] ?? true) === false;
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (isset($_GET['export'])) {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="imap-cleaner-statistics-'.$account.'.csv"');
            (new StatisticsTransfer($reader, $account))->export();
            exit;
        }
        transferResponse($accounts->metadata() + ['writable' => $writable]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_GET['account'])) {
        transferResponse(['error' => 'Choose an account.'], 400);
    }
    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    $rules = str_starts_with($type, 'multipart/form-data');
    if (!$rules && $type !== 'application/json') {
        transferResponse(['error' => 'Expected JSON or a rule file.'], 415);
    }
    if (($_SERVER['CONTENT_LENGTH'] ?? 0) > 8388608) {
        transferResponse(['error' => 'Choose a smaller batch.'], 413);
    }
    $input = $rules ? $_POST : json_decode(file_get_contents('php://input', false, null, 0, 8388609), true, 6, JSON_THROW_ON_ERROR);
    $token = $input['token'] ?? null;
    if ($token !== null && !$writable) {
        transferResponse(['error' => 'Dry mode is read-only.'], 403);
    }
    $db = $token === null ? $reader : SqliteStore::open();
    if ($rules) {
        transferResponse((new RuleManager($db, $account))->transfer($input, $_FILES['file'] ?? null, $token));
    }
    $result = (new StatisticsTransfer($db, $account))->transfer($input['files'] ?? [], ($input['correct'] ?? false) === true, $token);
    transferResponse($result);
} catch (InvalidArgumentException $e) {
    transferResponse(['error' => $e->getMessage()], 422);
} catch (OutOfBoundsException $e) {
    transferResponse(['error' => 'Unknown account.'], 404);
} catch (LogicException $e) {
    transferResponse(['error' => $e->getMessage()], 409);
} catch (JsonException | TypeError | ValueError | Sabre\VObject\ParseException $e) {
    transferResponse(['error' => 'Check the file format and values.'], 422);
} catch (Throwable $e) {
    transferResponse(['error' => 'Transfer unavailable. Please try again.'], 503);
}
