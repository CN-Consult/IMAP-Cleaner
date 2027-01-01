<?php

use ImapCleaner\Mcp\Queue;
use ImapCleaner\Storage\RuleManager;
use ImapCleaner\Storage\SqliteStore;
use ImapCleaner\Commands\ContinuousCleaner\DashboardAccounts;

require __DIR__.'/../../../access.php';
$root = dirname(__DIR__, 6);
require_once $root.'/vendor/autoload.php';
header('Content-Type: application/json');

function ruleResponse(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    $status = json_decode(file_get_contents($root.'/data/status.json'), true, flags: JSON_THROW_ON_ERROR);
    $workers = array_values(array_filter(array_column($status['accounts'], 'id')));
    if (!$workers) {
        ruleResponse(['error' => 'No initialized account.'], 503);
    }
    $reader = SqliteStore::read();
    $accounts = new DashboardAccounts($reader, $workers, $_GET['account'] ?? null);
    $account = $accounts->selected;
    $writable = ($status['dryRun'] ?? true) === false;
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $manager = new RuleManager($reader, $account);
        if (isset($_GET['history'])) {
            ruleResponse($manager->history((int) $_GET['history'], isset($_GET['run']) ? (int) $_GET['run'] : null));
        }
        ruleResponse($manager->listing() + $accounts->metadata() + ['writable' => $writable]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        ruleResponse(['error' => 'Method not allowed.'], 405);
    }
    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    if (str_starts_with($type, 'multipart/form-data')) {
        $input = ['action' => 'import'] + $_POST;
    } elseif ($type === 'application/json') {
        $input = json_decode(file_get_contents('php://input', false, null, 0, 16384), true, flags: JSON_THROW_ON_ERROR);
    } else {
        ruleResponse(['error' => 'Expected JSON or a file upload.'], 415);
    }
    if (in_array($input['action'] ?? '', ['campaigns','preview'], true)) {
        $info = array_find($accounts->accounts, static fn ($item) => $item['id'] === $account);
        $queue = new Queue($reader, $account, $info['mode'] === 'dry');
        if ($input['action'] === 'campaigns') {
            ruleResponse($queue->campaigns(30) + $queue->consolidations(30) + $accounts->metadata() + ['writable' => $writable]);
        }
        $rule = RuleManager::parse($input);
        ruleResponse($queue->previewCandidate($rule, includePreviews: true));
    }
    if (($input['action'] ?? '') === 'inspect') {
        ruleResponse(RuleManager::inspect($input));
    }
    if (($input['action'] ?? '') === 'test') {
        $manager = new RuleManager($reader, $account);
        ruleResponse($manager->test($input['sender'] ?? ''));
    }
    if (!$writable) {
        ruleResponse(['error' => 'Dry mode is read-only.'], 403);
    }
    $manager = new RuleManager(SqliteStore::open(), $account);
    ruleResponse(['changed' => $manager->change($input, $_FILES['file'] ?? null)]);
} catch (InvalidArgumentException $e) {
    ruleResponse(['error' => $e->getMessage()], 422);
} catch (OutOfBoundsException $e) {
    ruleResponse(['error' => 'Unknown account.'], 404);
} catch (LogicException $e) {
    ruleResponse(['error' => $e->getMessage()], 409);
} catch (JsonException | TypeError | Sabre\VObject\ParseException $e) {
    ruleResponse(['error' => 'Invalid rule data. Check the file format and values.'], 422);
} catch (Throwable $e) {
    ruleResponse(['error' => 'Rules unavailable. Refresh and try again.'], 503);
}
